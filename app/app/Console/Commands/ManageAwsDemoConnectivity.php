<?php

namespace App\Console\Commands;

use App\Enums\ConnectivityMode;
use App\Models\CloudAccount;
use App\Services\ConnectivityProvisioner;
use App\Services\WorkerExecutionGrantService;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ManageAwsDemoConnectivity extends Command
{
    protected $signature = 'connectivity:aws-demo
                            {action=plan : preflight, plan, apply, status, stop, or destroy}
                            {--account= : AWS cloud-account ID or exact name}
                            {--yes : Confirm apply, stop, or destroy without an interactive prompt}';

    protected $description = 'Validate, plan, provision, inspect, stop, or destroy the low-cost AWS WireGuard demonstration path';

    public function handle(ConnectivityProvisioner $provisioner): int
    {
        $action = strtolower((string) $this->argument('action'));
        if (! in_array($action, ['preflight', 'plan', 'apply', 'status', 'stop', 'destroy'], true)) {
            $this->error('Action must be one of: preflight, plan, apply, status, stop, destroy.');

            return self::INVALID;
        }

        $account = $this->resolveAccount();
        if (! $account) {
            return self::FAILURE;
        }

        if ($account->connectivity_mode !== ConnectivityMode::AwsVpc) {
            $this->error("AWS account '{$account->name}' is not configured for aws-vpc connectivity.");

            return self::FAILURE;
        }

        return match ($action) {
            'preflight' => $this->preflight($account, $provisioner),
            'plan' => $this->showPlan($account, $provisioner),
            'status' => $this->showStatus($account, $provisioner),
            'apply' => $this->apply($account, $provisioner),
            'stop' => $this->stop($account, $provisioner),
            'destroy' => $this->destroy($account, $provisioner),
        };
    }

    private function resolveAccount(): ?CloudAccount
    {
        $selector = trim((string) $this->option('account'));
        $query = CloudAccount::query()->where('provider', 'aws');

        if ($selector !== '') {
            $query->where(function ($query) use ($selector): void {
                if (ctype_digit($selector)) {
                    $query->whereKey((int) $selector)->orWhere('name', $selector);
                } else {
                    $query->where('name', $selector);
                }
            });
        }

        $accounts = $query->orderBy('id')->get();
        if ($accounts->isEmpty()) {
            $this->error('No matching AWS cloud account was found.');

            return null;
        }
        if ($accounts->count() > 1) {
            $this->error('More than one AWS account exists; select one with --account=<id-or-exact-name>.');
            $this->table(['ID', 'Name'], $accounts->map(fn (CloudAccount $account): array => [$account->id, $account->name]));

            return null;
        }

        return $accounts->first();
    }

    private function showPlan(CloudAccount $account, ConnectivityProvisioner $provisioner): int
    {
        if (! $this->validateAccount($account, $provisioner)) {
            return self::FAILURE;
        }

        $plan = $provisioner->generatePlan($account);
        $this->info("Low-cost AWS WireGuard plan for {$account->name} (ID {$account->id})");
        $this->table(
            ['Step', 'Operation', 'Purpose'],
            collect($plan['commands'])->map(fn (array $step): array => [$step['step'], $step['label'], $step['description']]),
        );
        $this->newLine();
        $this->info('Cost boundary: no managed AWS NAT Gateway is created.');
        foreach ($plan['warnings'] as $warning) {
            $this->warn($warning);
        }

        return self::SUCCESS;
    }

    private function preflight(CloudAccount $account, ConnectivityProvisioner $provisioner): int
    {
        if (! $this->validateAccount($account, $provisioner)) {
            return self::FAILURE;
        }

        $command = "test -r /workspace/aws/intelliconops-key.pem && ssh-keygen -y -f /workspace/aws/intelliconops-key.pem >/dev/null && aws sts get-caller-identity --profile intelliconops --query '{Account:Account,Arn:Arn}' --output table";

        try {
            $result = $this->executeAws($account, $command, 60);
        } catch (RuntimeException $exception) {
            $this->error('AWS demo preflight failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('AWS demo preflight passed without changing cloud resources.');
        $this->line('Roles Anywhere identity:');
        $this->line(trim((string) ($result['stdout'] ?? '')) ?: 'Authenticated.');
        $this->line('Mounted EC2 private key: readable and valid.');

        return self::SUCCESS;
    }

    private function showStatus(CloudAccount $account, ConnectivityProvisioner $provisioner): int
    {
        if (! $this->validateAccount($account, $provisioner)) {
            return self::FAILURE;
        }

        $config = $account->connectivity_config;
        $region = $config['aws_region'] ?? 'eu-west-2';
        $router = $config['router_instance_name'] ?? 'intelliconops-wg-router';
        $command = "aws ec2 describe-instances --region {$region} --profile intelliconops --filters 'Name=tag:Name,Values={$router}' 'Name=tag:ManagedBy,Values=IntelliconOps' 'Name=instance-state-name,Values=pending,running,stopping,stopped' --query 'Reservations[].Instances[].{Id:InstanceId,State:State.Name,PrivateIp:PrivateIpAddress,PublicIp:PublicIpAddress}' --output table";

        try {
            $result = $this->executeAws($account, $command, 60);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $state = $account->connectivity_state;
        $this->line('Database provisioned flag: '.(($state['provisioned'] ?? false) ? 'true' : 'false'));
        $this->line('Worker interface: '.($state['wg_interface'] ?? 'not captured'));
        $this->line(trim((string) ($result['stdout'] ?? '')) ?: 'No managed router instance found.');

        return self::SUCCESS;
    }

    private function apply(CloudAccount $account, ConnectivityProvisioner $provisioner): int
    {
        if (! $this->confirmed('apply')) {
            return self::FAILURE;
        }
        if (! $this->validateAccount($account, $provisioner)) {
            return self::FAILURE;
        }

        $stepNumbers = collect($provisioner->generatePlan($account)['commands'])->pluck('step')->all();
        foreach ($stepNumbers as $stepNumber) {
            $account->refresh();
            $step = collect($provisioner->generatePlan($account)['commands'])->firstWhere('step', $stepNumber);
            if (! is_array($step) || ! $this->runStep($account, $step)) {
                return self::FAILURE;
            }

            if ($stepNumber === 1) {
                try {
                    $this->captureVpcId($account, $this->lastResult);
                } catch (RuntimeException $exception) {
                    $this->error($exception->getMessage());

                    return self::FAILURE;
                }
            }
            if ($stepNumber === 18 && ! $this->captureAndActivateTunnel($account, $this->lastResult)) {
                return self::FAILURE;
            }
        }

        $account->refresh();
        foreach ($provisioner->generatePlan($account)['verify_commands'] as $step) {
            if (! $this->runStep($account, $step)) {
                $this->error('Provisioning completed, but verification failed; the account was not marked provisioned.');

                return self::FAILURE;
            }
        }

        $state = array_merge($account->connectivity_state, [
            'provisioned' => true,
            'provisioned_at' => now()->toIso8601String(),
            'mode' => ConnectivityMode::AwsVpc->value,
            'plan_generated' => true,
            'cost_model' => 'ec2-router-nat',
            'router_power_state' => 'running',
        ]);
        unset($state['router_stopped_at']);
        $account->setConnectivityState($state);
        $account->save();
        Audit::record('cloud_account.aws_demo_applied', $account, null, ['cost_model' => 'ec2-router-nat']);
        $this->info('AWS WireGuard demo connectivity is provisioned and verified.');

        return self::SUCCESS;
    }

    private function stop(CloudAccount $account, ConnectivityProvisioner $provisioner): int
    {
        if (! $this->confirmed('stop')) {
            return self::FAILURE;
        }
        if (! $this->validateAccount($account, $provisioner)) {
            return self::FAILURE;
        }

        $config = $account->connectivity_config;
        $region = $config['aws_region'] ?? 'eu-west-2';
        $router = $config['router_instance_name'] ?? 'intelliconops-wg-router';
        $command = "running_ids=\$(aws ec2 describe-instances --region {$region} --profile intelliconops --filters 'Name=tag:Name,Values={$router}' 'Name=tag:ManagedBy,Values=IntelliconOps' 'Name=instance-state-name,Values=running' --query 'Reservations[].Instances[].InstanceId' --output text) && stopped_ids=\$(aws ec2 describe-instances --region {$region} --profile intelliconops --filters 'Name=tag:Name,Values={$router}' 'Name=tag:ManagedBy,Values=IntelliconOps' 'Name=instance-state-name,Values=stopped' --query 'Reservations[].Instances[].InstanceId' --output text) && if [ -n \"\$running_ids\" ] && [ \"\$running_ids\" != None ]; then aws ec2 stop-instances --region {$region} --profile intelliconops --instance-ids \$running_ids >/dev/null && aws ec2 wait instance-stopped --region {$region} --profile intelliconops --instance-ids \$running_ids && echo 'Managed router stopped'; elif [ -n \"\$stopped_ids\" ] && [ \"\$stopped_ids\" != None ]; then echo 'Managed router already stopped'; else echo 'No managed router instance found'; fi";

        try {
            $result = $this->executeAws($account, $command, 900);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $output = trim((string) ($result['stdout'] ?? ''));
        if (str_contains($output, 'No managed router instance found')) {
            $this->warn($output);

            return self::SUCCESS;
        }

        $interface = $account->connectivity_state['wg_interface'] ?? 'wg'.$account->id;
        try {
            app(WorkerExecutionGrantService::class)->post(
                $this->worker()->withQueryParameters(['interface' => $interface]),
                '/v1/wireguard/down',
                [],
            );
        } catch (\Throwable $exception) {
            $this->warn('The router stopped, but the worker tunnel could not be lowered: '.$exception->getMessage());
        }

        $account->setConnectivityState(array_merge($account->connectivity_state, [
            'router_power_state' => 'stopped',
            'router_stopped_at' => now()->toIso8601String(),
        ]));
        $account->save();
        Audit::record('cloud_account.aws_demo_stopped', $account);
        $this->info($output ?: 'Managed router stopped.');
        $this->warn('The EBS volume and associated public IPv4 address remain allocated. Run apply --yes to restart or destroy --yes to remove the demo.');

        return self::SUCCESS;
    }

    private function destroy(CloudAccount $account, ConnectivityProvisioner $provisioner): int
    {
        if (! $this->confirmed('destroy')) {
            return self::FAILURE;
        }
        if (! $this->validateAccount($account, $provisioner)) {
            return self::FAILURE;
        }

        foreach ($provisioner->generateTeardownPlan($account)['commands'] as $step) {
            if (! $this->runStep($account, $step)) {
                $this->error('Teardown stopped. Database and worker state were retained so the operation can be retried safely.');

                return self::FAILURE;
            }
        }

        $interface = $account->connectivity_state['wg_interface'] ?? 'wg'.$account->id;
        try {
            app(WorkerExecutionGrantService::class)->post(
                $this->worker()->withQueryParameters(['interface' => $interface, 'remove_config' => 'true']),
                '/v1/wireguard/down',
                [],
            )->throw();
        } catch (\Throwable $exception) {
            $this->warn('Cloud resources were removed, but the worker tunnel config could not be cleared automatically: '.$exception->getMessage());

            return self::FAILURE;
        }

        $account->setConnectivityState([]);
        $config = $account->connectivity_config;
        unset($config['aws_vpc_id'], $config['workload_nat_enabled']);
        $account->setConnectivityConfig($config);
        $account->save();
        Audit::record('cloud_account.aws_demo_destroyed', $account);
        $this->info('AWS demo resources and the worker tunnel configuration were removed.');

        return self::SUCCESS;
    }

    /** @var array<string, mixed> */
    private array $lastResult = [];

    /** @param array{step: int, label: string, command: string} $step */
    private function runStep(CloudAccount $account, array $step): bool
    {
        $this->line("[{$step['step']}] {$step['label']}");
        try {
            $this->lastResult = $this->executeAws($account, $step['command']);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return false;
        }
        $this->info('    OK');

        return true;
    }

    /** @return array<string, mixed> */
    private function executeAws(CloudAccount $account, string $command, int $timeout = 3600): array
    {
        $settings = $account->settings;
        $response = app(WorkerExecutionGrantService::class)->post(
            $this->worker()->timeout($timeout + 30),
            '/v1/cli/execute',
            [
                'command' => $command,
                'provider' => 'aws',
                'timeout_seconds' => $timeout,
                'aws_role_arn' => $settings['aws_role_arn'] ?? null,
                'aws_trust_anchor_arn' => $settings['aws_trust_anchor_arn'] ?? null,
                'aws_profile_arn' => $settings['aws_profile_arn'] ?? null,
            ],
        );

        if ($response->failed()) {
            throw new RuntimeException("Worker returned HTTP {$response->status()}: ".$response->body());
        }
        $result = $response->json();
        if (! is_array($result) || ! ($result['success'] ?? false)) {
            $message = $result['error'] ?? $result['stderr'] ?? 'AWS command failed without diagnostics.';
            throw new RuntimeException((string) $message);
        }

        return $result;
    }

    private function captureVpcId(CloudAccount $account, array $result): void
    {
        if (! preg_match('/VPC_ID:(vpc-[a-f0-9]+)/', (string) ($result['stdout'] ?? ''), $matches)) {
            throw new RuntimeException('Step 1 succeeded but did not return a VPC ID.');
        }
        $config = $account->connectivity_config;
        $config['aws_vpc_id'] = $matches[1];
        $account->setConnectivityConfig($config);
        $account->save();
    }

    private function captureAndActivateTunnel(CloudAccount $account, array $result): bool
    {
        if (! preg_match('/__WGHOST_BEGIN__\s*(.+?)\s*__WGHOST_END__/s', (string) ($result['stdout'] ?? ''), $matches)) {
            $this->error('WireGuard setup succeeded but did not return the client configuration.');

            return false;
        }

        $interface = 'wg'.$account->id;
        $config = trim($matches[1]);
        $response = app(WorkerExecutionGrantService::class)->post(
            $this->worker()->timeout(120),
            '/v1/wireguard/up',
            [
                'config' => $config,
                'interface' => $interface,
            ],
        );
        if ($response->failed() || ! $response->json('success')) {
            $this->error('The worker rejected the captured WireGuard configuration: '.($response->json('error') ?? $response->body()));

            return false;
        }

        $account->setConnectivityState(array_merge($account->connectivity_state, [
            'host_wg_config' => $config,
            'wg_interface' => $interface,
        ]));
        $account->save();

        return true;
    }

    private function validateAccount(CloudAccount $account, ConnectivityProvisioner $provisioner): bool
    {
        $validation = $provisioner->validate($account);
        if ($validation['valid']) {
            return true;
        }
        foreach ($validation['errors'] as $error) {
            $this->error($error);
        }

        return false;
    }

    private function confirmed(string $action): bool
    {
        if ($this->option('yes')) {
            return true;
        }

        $this->error("{$action} changes AWS resources. Re-run with --yes after reviewing the plan.");

        return false;
    }

    private function worker(): PendingRequest
    {
        return Http::withToken((string) config('services.intelliconops_worker.token'))->acceptJson();
    }
}
