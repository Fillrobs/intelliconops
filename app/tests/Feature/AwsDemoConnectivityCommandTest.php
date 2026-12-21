<?php

namespace Tests\Feature;

use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use App\Services\ConnectivityProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AwsDemoConnectivityCommandTest extends TestCase
{
    use RefreshDatabase;

    private CloudAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $administrator = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $this->account = CloudAccount::create([
            'name' => 'AWS Demo',
            'provider' => 'aws',
            'settings' => [
                'aws_role_arn' => 'arn:aws:iam::123456789012:role/intelliconops-worker',
                'aws_trust_anchor_arn' => 'arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/anchor-id',
                'aws_profile_arn' => 'arn:aws:rolesanywhere:eu-west-2:123456789012:profile/profile-id',
                'connectivity_mode' => 'aws-vpc',
                'connectivity_config' => [
                    'aws_region' => 'eu-west-2',
                    'vpc_cidr' => '10.1.0.0/16',
                    'public_subnet_cidr' => '10.1.0.0/24',
                    'private_subnet_cidr' => '10.1.1.0/24',
                    'router_private_ip' => '10.1.0.10',
                    'router_instance_type' => 't4g.nano',
                    'router_instance_name' => 'intelliconops-wg-router',
                    'wg_tunnel_subnet' => '10.99.1.0/24',
                    'wg_listen_port' => '51820',
                    'key_name' => 'intelliconops-key',
                ],
            ],
            'enabled' => true,
            'created_by' => $administrator->id,
        ]);
    }

    public function test_plan_is_read_only_and_reports_the_low_cost_boundary(): void
    {
        Http::fake();

        $exitCode = Artisan::call('connectivity:aws-demo', [
            'action' => 'plan',
            '--account' => (string) $this->account->id,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('no managed AWS NAT Gateway is created', Artisan::output());
        Http::assertNothingSent();
    }

    public function test_apply_requires_explicit_confirmation(): void
    {
        Http::fake();

        $exitCode = Artisan::call('connectivity:aws-demo', [
            'action' => 'apply',
            '--account' => (string) $this->account->id,
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Re-run with --yes', Artisan::output());
        Http::assertNothingSent();
    }

    public function test_preflight_checks_roles_anywhere_and_the_mounted_ec2_key_without_confirmation(): void
    {
        Http::fake([
            '*/v1/cli/execute' => Http::response([
                'success' => true,
                'exit_code' => 0,
                'stdout' => "Account  123456789012\nArn  arn:aws:sts::123456789012:assumed-role/demo/session",
                'stderr' => null,
            ]),
        ]);

        $exitCode = Artisan::call('connectivity:aws-demo', [
            'action' => 'preflight',
            '--account' => (string) $this->account->id,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('passed without changing cloud resources', Artisan::output());
        Http::assertSent(fn ($request): bool => $request['provider'] === 'aws'
            && str_contains($request['command'], 'ssh-keygen -y -f /workspace/aws/intelliconops-key.pem')
            && str_contains($request['command'], 'aws sts get-caller-identity')
            && ! str_contains($request['command'], 'ec2 run-instances'));
    }

    public function test_stop_requires_explicit_confirmation(): void
    {
        Http::fake();

        $exitCode = Artisan::call('connectivity:aws-demo', [
            'action' => 'stop',
            '--account' => (string) $this->account->id,
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Re-run with --yes', Artisan::output());
        Http::assertNothingSent();
    }

    public function test_stop_targets_only_the_managed_router_and_records_stopped_state(): void
    {
        $this->account->setConnectivityState([
            'provisioned' => true,
            'wg_interface' => 'wg'.$this->account->id,
        ]);
        $this->account->save();

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/v1/cli/execute')) {
                return Http::response([
                    'success' => true,
                    'exit_code' => 0,
                    'stdout' => 'Managed router stopped',
                    'stderr' => null,
                ]);
            }

            return Http::response(['success' => true, 'exit_code' => 0, 'stdout' => 'Tunnel is down.']);
        });

        $exitCode = Artisan::call('connectivity:aws-demo', [
            'action' => 'stop',
            '--account' => (string) $this->account->id,
            '--yes' => true,
        ]);

        $this->assertSame(0, $exitCode);
        $this->account->refresh();
        $this->assertSame('stopped', $this->account->connectivity_state['router_power_state']);
        $this->assertNotEmpty($this->account->connectivity_state['router_stopped_at']);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v1/cli/execute')
            && str_contains($request['command'], 'Name=tag:Name,Values=intelliconops-wg-router')
            && str_contains($request['command'], 'Name=tag:ManagedBy,Values=IntelliconOps')
            && str_contains($request['command'], 'stop-instances'));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v1/wireguard/down')
            && $request->url() === config('services.intelliconops_worker.url').'/v1/wireguard/down?interface=wg'.$this->account->id);
    }

    public function test_security_groups_are_created_when_missing_and_reused_on_repeat(): void
    {
        $steps = collect(app(ConnectivityProvisioner::class)->generatePlan($this->account)['commands'])->keyBy('step');
        $fakeAws = <<<'BASH'
aws() {
    printf 'AWS_CALL %s\n' "$*" >&2
    case "$*" in
        *describe-vpcs*) echo vpc-demo ;;
        *describe-security-groups*) echo "$GROUP_EXISTS" ;;
        *create-security-group*) echo sg-demo ;;
        *) echo "Unexpected AWS command" >&2; return 1 ;;
    esac
}
BASH;
        foreach (['None', 'sg-demo'] as $existing) {
            $process = new Process(['sh', '-c', $fakeAws."\n".$steps[10]['command']], env: [
                'GROUP_EXISTS' => $existing,
            ]);
            $process->mustRun();
            $calls = $process->getErrorOutput();
            $this->assertStringContainsString('Name=group-name,Values=intelliconops-workload-sg', $calls);
            $this->assertStringContainsString('Name=vpc-id,Values=vpc-demo', $calls);
            if ($existing === 'None') {
                $this->assertStringContainsString('--group-name intelliconops-workload-sg', $calls);
                $this->assertStringContainsString('Key=ManagedBy,Value=IntelliconOps', $calls);
                $this->assertSame(2, substr_count($calls, 'AWS_CALL ec2 create-security-group'));
            } else {
                $this->assertStringNotContainsString('create-security-group', $calls);
            }
        }
    }

    public function test_workload_ingress_is_private_repeatable_and_fails_on_permission_errors(): void
    {
        $steps = collect(app(ConnectivityProvisioner::class)->generatePlan($this->account)['commands'])->keyBy('step');
        $fakeAws = <<<'BASH'
aws() {
    case "$*" in
        *describe-vpcs*) echo vpc-demo ;;
        *describe-security-groups*)
            case "$*" in *intelliconops-workload-sg*) echo sg-workload ;; *) echo sg-router ;; esac ;;
        *authorize-security-group-ingress*)
            case "$*" in
                *sg-workload*)
                    printf 'WORKLOAD_RULE %s\n' "$*"
                    if [ "$RULE_ERROR" != none ]; then echo "$RULE_ERROR" >&2; return 1; fi ;;
            esac ;;
        *) echo "Unexpected AWS command" >&2; return 1 ;;
    esac
}
BASH;
        foreach (['none', 'InvalidPermission.Duplicate', 'AccessDenied'] as $error) {
            $process = new Process(['sh', '-c', $fakeAws."\n".$steps[11]['command']], env: [
                'RULE_ERROR' => $error,
            ]);
            $process->run();
            if ($error === 'AccessDenied') {
                $this->assertFalse($process->isSuccessful());
                $this->assertStringContainsString('AccessDenied', $process->getErrorOutput());
            } else {
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $rules = collect(explode("\n", $process->getOutput()))->filter(fn ($line) => str_starts_with($line, 'WORKLOAD_RULE'));
                $this->assertCount(2, $rules);
                $this->assertStringContainsString('--protocol -1 --cidr 10.1.0.0/16', $rules->implode("\n"));
                $this->assertStringContainsString('--protocol -1 --cidr 10.99.1.0/24', $rules->implode("\n"));
                $this->assertStringNotContainsString('0.0.0.0/0', $rules->implode("\n"));
            }
        }
    }

    public function test_teardown_covers_only_tagged_router_and_workload_security_groups(): void
    {
        $plan = app(ConnectivityProvisioner::class)->generateTeardownPlan($this->account);
        $step = collect($plan['commands'])->firstWhere('step', 5);
        $this->assertStringContainsString('intelliconops-wg-sg intelliconops-workload-sg', $step['command']);
        $this->assertStringContainsString('Name=tag:ManagedBy,Values=IntelliconOps', $step['command']);
        $this->assertStringContainsString('Name=vpc-id,Values=$vpc_id', $step['command']);

        foreach (array_merge(
            app(ConnectivityProvisioner::class)->generatePlan($this->account)['commands'],
            $plan['commands'],
        ) as $command) {
            (new Process(['sh', '-n', '-c', $command['command']]))->mustRun();
        }
    }

    public function test_security_group_creation_failure_stops_the_step(): void
    {
        $step = collect(app(ConnectivityProvisioner::class)->generatePlan($this->account)['commands'])->firstWhere('step', 10);
        $fakeAws = <<<'SHELL'
aws() {
    case "$*" in
        *describe-vpcs*) echo vpc-demo ;;
        *describe-security-groups*) echo None ;;
        *create-security-group*) echo AccessDenied >&2; return 1 ;;
        *) return 1 ;;
    esac
}
SHELL;
        $process = new Process(['sh', '-c', $fakeAws."\n".$step['command']]);
        $process->run();
        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('AccessDenied', $process->getErrorOutput());
        $this->assertStringNotContainsString('Workload SG:', $process->getOutput());
    }

    public function test_teardown_stops_if_a_security_group_is_still_in_use(): void
    {
        $step = collect(app(ConnectivityProvisioner::class)->generateTeardownPlan($this->account)['commands'])->firstWhere('step', 5);
        $fakeAws = <<<'SHELL'
aws() {
    case "$*" in
        *describe-vpcs*) echo vpc-demo ;;
        *describe-security-groups*) echo sg-demo ;;
        *delete-security-group*) echo DependencyViolation >&2; return 1 ;;
        *) return 1 ;;
    esac
}
SHELL;
        $process = new Process(['sh', '-c', $fakeAws."\n".$step['command']]);
        $process->run();
        $this->assertFalse($process->isSuccessful());
        $this->assertStringContainsString('DependencyViolation', $process->getErrorOutput());
    }

    public function test_status_uses_the_saved_roles_anywhere_arns(): void
    {
        Http::fake([
            '*/v1/cli/execute' => Http::response([
                'success' => true,
                'exit_code' => 0,
                'stdout' => 'No managed router instance found.',
                'stderr' => null,
            ]),
        ]);

        $exitCode = Artisan::call('connectivity:aws-demo', [
            'action' => 'status',
            '--account' => (string) $this->account->id,
        ]);

        $this->assertSame(0, $exitCode);
        Http::assertSent(fn ($request): bool => $request['provider'] === 'aws'
            && $request['aws_role_arn'] === 'arn:aws:iam::123456789012:role/intelliconops-worker'
            && str_contains($request['command'], 'describe-instances'));
    }
}
