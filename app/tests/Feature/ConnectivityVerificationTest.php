<?php

namespace Tests\Feature;

use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use App\Services\CloudWorker;
use App\Services\ConnectivityProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConnectivityVerificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private CloudAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withSession(['_token' => 'test-token']);
        $this->admin = User::factory()->create([
            'role_id' => Role::where('name', 'administrator')->value('id'),
        ]);
        $this->account = CloudAccount::create([
            'name' => 'Azure WireGuard test',
            'provider' => 'azure',
            'tenant_id' => 'tenant-id',
            'subscription_id' => 'subscription-id',
            'client_id' => 'client-id',
            'credentials' => ['client_secret' => 'client-secret'],
            'settings' => [
                'connectivity_mode' => 'digital-ocean',
                'connectivity_config' => [
                    'vnet_resource_group' => 'rg-network',
                    'vnet_address_space' => '10.0.0.0/16',
                    'workload_subnet_prefix' => '10.0.0.0/24',
                    'wg_tunnel_subnet' => '10.99.0.0/24',
                    'router_vm_name' => 'wireguard-router',
                    'azure_router_private_ip' => '10.0.0.100',
                    'do_public_ip' => '203.0.113.10',
                ],
            ],
            'enabled' => true,
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_verification_plan_uses_executable_checks_for_worker_and_router(): void
    {
        $commands = collect(app(ConnectivityProvisioner::class)->generatePlan($this->account)['verify_commands'])
            ->values();

        $this->assertStringStartsWith('python3 -c ', $commands[0]['command']);
        $this->assertStringContainsString('10.99.0.2', $commands[0]['command']);
        $this->assertStringStartsWith('python3 -c ', $commands[1]['command']);
        $this->assertStringContainsString('10.0.0.100', $commands[1]['command']);
        $this->assertStringContainsString('az vm run-command invoke', $commands[2]['command']);
        $this->assertStringContainsString('WIREGUARD_HANDSHAKE_OK', $commands[2]['command']);
    }

    public function test_provisioning_plan_adds_private_workload_nat_without_renumbering_verification(): void
    {
        $plan = app(ConnectivityProvisioner::class)->generatePlan($this->account);
        $commands = collect($plan['commands'])->keyBy('step');

        $this->assertStringContainsString('public-ip create', $commands[6]['command']);
        $this->assertStringContainsString('intelliconops-workload-nat-pip', $commands[6]['command']);
        $this->assertStringContainsString('nat gateway create', $commands[7]['command']);
        $this->assertStringContainsString('--nat-gateway intelliconops-workload-nat', $commands[8]['command']);
        $this->assertSame('Create WireGuard router VM', $commands[10]['label']);
        $this->assertStringContainsString('--ip-forwarding true', $commands[10]['command']);
        $this->assertStringContainsString('net.ipv4.ip_forward=1', $commands[12]['command']);
        $this->assertStringContainsString('/etc/sysctl.d/99-intelliconops-wireguard.conf', $commands[12]['command']);
        $lastProvisioningStep = collect($plan['commands'])->max('step');
        $this->assertSame(
            [$lastProvisioningStep + 1, $lastProvisioningStep + 2, $lastProvisioningStep + 3],
            collect($plan['verify_commands'])->pluck('step')->all(),
        );
    }

    public function test_wireguard_peer_address_is_unique_for_each_release_stage(): void
    {
        foreach (['local' => '10.99.0.1/32', 'staging' => '10.99.0.3/32', 'production' => '10.99.0.4/32'] as $environment => $address) {
            config([
                'app.env' => $environment,
                'connectivity.wireguard_peer_octet' => null,
            ]);

            $command = collect(app(ConnectivityProvisioner::class)->generatePlan($this->account)['commands'])
                ->firstWhere('label', 'Configure WireGuard on router & capture host config')['command'];

            $this->assertStringContainsString("Address = {$address}", $command);
            $this->assertStringContainsString('upsert_wg_peer', $command);
        }
    }

    public function test_wireguard_peer_octet_can_be_explicitly_overridden(): void
    {
        config([
            'app.env' => 'production',
            'connectivity.wireguard_peer_octet' => 9,
        ]);

        $command = collect(app(ConnectivityProvisioner::class)->generatePlan($this->account)['commands'])
            ->firstWhere('label', 'Configure WireGuard on router & capture host config')['command'];

        $this->assertStringContainsString('Address = 10.99.0.9/32', $command);
    }

    public function test_aws_router_setup_embeds_a_valid_peer_preserving_shell_script(): void
    {
        config(['connectivity.wireguard_peer_octet' => null]);
        $this->account->update([
            'provider' => 'aws',
            'settings' => [
                'connectivity_mode' => 'aws-vpc',
                'connectivity_config' => [
                    'aws_region' => 'eu-west-2',
                    'vpc_cidr' => '10.1.0.0/16',
                    'private_subnet_cidr' => '10.1.1.0/24',
                    'wg_tunnel_subnet' => '10.99.1.0/24',
                    'key_name' => 'test-key',
                ],
            ],
        ]);

        $command = collect(app(ConnectivityProvisioner::class)->generatePlan($this->account)['commands'])
            ->firstWhere('label', 'Generate WireGuard keys and configure router')['command'];

        $this->assertMatchesRegularExpression("/printf %s '[A-Za-z0-9+\\/=]+' \\| ssh/", $command);
        preg_match("/printf %s '([A-Za-z0-9+\\/=]+)' \\| ssh/", $command, $matches);
        $script = base64_decode($matches[1], true);

        $this->assertIsString($script);
        $this->assertStringContainsString('upsert_wg_peer 10.99.1.1/32', $script);
        $this->assertStringContainsString('if ! sudo test -f /etc/wireguard/wg0.conf', $script);
        $this->assertStringContainsString('UPLINK=$(ip -o -4 route show default', $script);
        $this->assertStringContainsString('-s 10.1.1.0/24 -o $UPLINK -j MASQUERADE', $script);
        $this->assertStringContainsString('awk \'BEGIN { peer=0 }', $script);

        $syntax = new Process(['sh', '-n']);
        $syntax->setInput($script);
        $syntax->run();
        $this->assertSame(0, $syntax->getExitCode(), $syntax->getErrorOutput());
    }

    public function test_aws_plan_uses_router_nat_and_never_creates_a_managed_nat_gateway(): void
    {
        $this->account->update([
            'provider' => 'aws',
            'settings' => [
                'connectivity_mode' => 'aws-vpc',
                'connectivity_config' => [
                    'aws_region' => 'eu-west-2',
                    'vpc_cidr' => '10.1.0.0/16',
                    'public_subnet_cidr' => '10.1.0.0/24',
                    'private_subnet_cidr' => '10.1.1.0/24',
                    'router_private_ip' => '10.1.0.10',
                    'wg_tunnel_subnet' => '10.99.1.0/24',
                    'wg_listen_port' => '51820',
                    'router_instance_type' => 't4g.nano',
                    'key_name' => 'intelliconops-key',
                ],
            ],
        ]);

        $plan = app(ConnectivityProvisioner::class)->generatePlan($this->account);
        $allCommands = collect($plan['commands'])->pluck('command')->implode("\n");
        $commands = collect($plan['commands'])->keyBy('step');

        $this->assertStringNotContainsString('create-nat-gateway', $allCommands);
        $this->assertStringNotContainsString('--nat-gateway-id', $allCommands);
        $this->assertSame('Create private workload route table', $commands[8]['label']);
        $this->assertSame('Assign stable Elastic IP to router', $commands[13]['label']);
        $this->assertSame('Route workload internet traffic through router', $commands[17]['label']);
        $this->assertStringContainsString('--network-interface-id', $commands[17]['command']);
        $this->assertStringContainsString('import-key-pair', $commands[12]['command']);
        $this->assertStringContainsString('No managed NAT Gateway is created', implode(' ', $plan['warnings']));

        foreach ($plan['commands'] as $step) {
            $syntax = new Process(['sh', '-n']);
            $syntax->setInput($step['command']);
            $syntax->run();
            $this->assertSame(0, $syntax->getExitCode(), "Provisioning step {$step['step']}: ".$syntax->getErrorOutput());
        }

        $teardownCommands = collect(app(ConnectivityProvisioner::class)->generateTeardownPlan($this->account))
            ->get('commands');
        $teardown = collect($teardownCommands)->pluck('command')->implode("\n");
        $this->assertStringNotContainsString('delete-nat-gateway', $teardown);
        $this->assertStringNotContainsString('Addresses[].AllocationId', $teardown);
        $this->assertStringContainsString('intelliconops-wg-router-eip', $teardown);

        foreach ($teardownCommands as $step) {
            $syntax = new Process(['sh', '-n']);
            $syntax->setInput($step['command']);
            $syntax->run();
            $this->assertSame(0, $syntax->getExitCode(), "Teardown step {$step['step']}: ".$syntax->getErrorOutput());
        }
    }

    public function test_aws_validation_rejects_subnets_outside_the_vpc(): void
    {
        $this->account->update([
            'provider' => 'aws',
            'settings' => [
                'connectivity_mode' => 'aws-vpc',
                'connectivity_config' => [
                    'aws_region' => 'eu-west-2',
                    'vpc_cidr' => '10.1.0.0/16',
                    'public_subnet_cidr' => '10.2.0.0/24',
                    'private_subnet_cidr' => '10.1.1.0/24',
                    'router_private_ip' => '10.2.0.10',
                    'key_name' => 'intelliconops-key',
                ],
            ],
        ]);

        $validation = app(ConnectivityProvisioner::class)->validate($this->account);

        $this->assertFalse($validation['valid']);
        $this->assertContains('The public subnet must be contained within the VPC CIDR.', $validation['errors']);
    }

    public function test_all_verification_commands_are_allowed_and_forwarded_unchanged(): void
    {
        Http::fake([
            '*/v1/cli/execute' => Http::response([
                'success' => true,
                'exit_code' => 0,
                'stdout' => 'OK',
                'stderr' => null,
            ]),
        ]);

        $commands = app(ConnectivityProvisioner::class)->generatePlan($this->account)['verify_commands'];

        foreach ($commands as $command) {
            $this->actingAs($this->admin)
                ->postJson(route('cloud-accounts.connectivity.execute', $this->account), [
                    'command' => $command['command'],
                    'step' => $command['step'],
                ])
                ->assertOk()
                ->assertJsonPath('success', true);
        }

        foreach ($commands as $command) {
            Http::assertSent(fn ($request) => $request['command'] === $command['command']);
        }
        Http::assertSentCount(3);
    }

    public function test_nat_provisioning_commands_are_allowed_and_forwarded_unchanged(): void
    {
        Http::fake([
            '*/v1/cli/execute' => Http::response([
                'success' => true,
                'exit_code' => 0,
                'stdout' => 'OK',
                'stderr' => null,
            ]),
        ]);

        $commands = collect(app(ConnectivityProvisioner::class)->generatePlan($this->account)['commands'])
            ->whereIn('step', [6, 7, 8]);

        foreach ($commands as $command) {
            $this->actingAs($this->admin)
                ->postJson(route('cloud-accounts.connectivity.execute', $this->account), [
                    'command' => $command['command'],
                    'step' => $command['step'],
                ])
                ->assertOk()
                ->assertJsonPath('success', true);
        }

        foreach ($commands as $command) {
            Http::assertSent(fn ($request) => $request['command'] === $command['command']);
        }
        Http::assertSentCount(3);
    }

    public function test_connectivity_page_transports_commands_as_base64_data(): void
    {
        Http::fake([
            '*/v1/automation/ssh-key' => Http::response([
                'configured' => true,
                'fingerprint' => 'SHA256:test-fingerprint',
                'message' => 'Automation SSH keypair is ready.',
            ]),
        ]);
        $commands = app(ConnectivityProvisioner::class)->generatePlan($this->account)['verify_commands'];

        $response = $this->actingAs($this->admin)
            ->get(route('cloud-accounts.connectivity', [$this->account, $this->account->provider]))
            ->assertOk();

        foreach ($commands as $command) {
            $response->assertSee('data-command="'.base64_encode($command['command']).'"', false);
        }
        $response->assertSee('SHA256:test-fingerprint');
        $response->assertDontSee('isGatewayPoll');
    }

    public function test_connectivity_page_identifies_a_stale_interface_that_owns_the_saved_aws_routes(): void
    {
        $this->configureAwsAccountWithCapturedTunnel();

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/automation/ssh-key')) {
                return Http::response([
                    'configured' => true,
                    'fingerprint' => 'SHA256:test-fingerprint',
                    'message' => 'Automation SSH keypair is ready.',
                ]);
            }
            if (str_ends_with($request->url(), '/v1/wireguard/status')) {
                return Http::response([
                    'success' => true,
                    'exit_code' => 0,
                    'stdout' => "interface: wg15\n  public key: old-host-key\n\npeer: old-router-key\n  endpoint: 192.0.2.64:51820\n  allowed ips: 10.1.0.0/16, 10.99.1.2/32\n  transfer: 0 B received, 20 KiB sent",
                    'stderr' => null,
                ]);
            }

            return Http::response([], 404);
        });

        $this->actingAs($this->admin)
            ->get(route('cloud-accounts.connectivity', [$this->account, 'aws']))
            ->assertOk()
            ->assertSee('Tunnel health')
            ->assertSee('An obsolete interface owns one or more routes required by the saved tunnel.')
            ->assertSee('wg15')
            ->assertSee('192.0.2.64:51820')
            ->assertSee('Retire stale interface and activate saved tunnel');
    }

    public function test_tunnel_recovery_retires_only_detected_conflicts_and_activates_the_saved_interface(): void
    {
        $this->configureAwsAccountWithCapturedTunnel();

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/v1/wireguard/status')) {
                return Http::response([
                    'success' => true,
                    'exit_code' => 0,
                    'stdout' => "interface: wg15\n  public key: old-host-key\n\npeer: old-router-key\n  endpoint: 192.0.2.64:51820\n  allowed ips: 10.1.0.0/16, 10.99.1.2/32",
                    'stderr' => null,
                ]);
            }
            if (str_contains($request->url(), '/v1/wireguard/down')) {
                return Http::response(['success' => true, 'exit_code' => 0, 'stdout' => 'Tunnel wg15 is down.']);
            }
            if (str_ends_with($request->url(), '/v1/wireguard/up')) {
                return Http::response(['success' => true, 'exit_code' => 0, 'stdout' => 'Tunnel is up.']);
            }

            return Http::response([], 404);
        });

        $this->actingAs($this->admin)
            ->post(route('cloud-accounts.connectivity.recover', $this->account))
            ->assertRedirect()
            ->assertSessionHas('success', 'Retired wg15 and activated wg'.$this->account->id.'. Run the verification steps to confirm its handshake.');

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), '/v1/wireguard/down')
            && str_contains($request->url(), 'interface=wg15')
            && str_contains($request->url(), 'remove_config=true'));
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/wireguard/up')
            && $request['interface'] === 'wg'.$this->account->id
            && str_contains($request['config'], 'Endpoint = 198.51.100.70:51820'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'cloud_account.connectivity_tunnel_recovered',
            'auditable_id' => $this->account->id,
        ]);
    }

    public function test_aws_workload_nat_uses_account_roles_anywhere_credentials_and_saved_vpc(): void
    {
        $this->configureAwsAccountWithCapturedTunnel();

        Http::fake([
            '*/v1/connectivity/workload-nat' => Http::response([
                'success' => true,
                'enabled' => true,
                'message' => 'Workload NAT enabled.',
                'details' => [],
            ]),
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('cloud-accounts.connectivity.workload-nat', $this->account), ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('success', true);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/v1/connectivity/workload-nat')
            && $request['credentials']['aws_role_arn'] === 'arn:aws:iam::123456789012:role/intelliconops-worker'
            && $request['credentials']['aws_trust_anchor_arn'] === 'arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/anchor-id'
            && $request['credentials']['aws_profile_arn'] === 'arn:aws:rolesanywhere:eu-west-2:123456789012:profile/profile-id'
            && $request['cloud_config']['aws_vpc_id'] === 'vpc-test'
            && $request['cloud_config']['router_security_group_name'] === 'intelliconops-wg-sg');
    }

    public function test_aws_capture_step_reports_automatic_tunnel_activation_failure(): void
    {
        $this->configureAwsAccountWithCapturedTunnel();
        $step = collect(app(ConnectivityProvisioner::class)->generatePlan($this->account)['commands'])->firstWhere('step', 18);
        $captured = "__WGHOST_BEGIN__\n[Interface]\nAddress = 10.99.1.1/32\nPrivateKey = replacement-private-key\n\n[Peer]\nPublicKey = replacement-router-key\nEndpoint = 198.51.100.70:51820\nAllowedIPs = 10.1.0.0/16, 10.99.1.2/32\n__WGHOST_END__";

        Http::fake(function ($request) use ($captured) {
            if (str_ends_with($request->url(), '/v1/cli/execute')) {
                return Http::response(['success' => true, 'exit_code' => 0, 'stdout' => $captured, 'stderr' => null]);
            }
            if (str_ends_with($request->url(), '/v1/wireguard/up')) {
                return Http::response([
                    'success' => false,
                    'exit_code' => 2,
                    'stdout' => '',
                    'stderr' => 'RTNETLINK answers: File exists',
                    'error' => 'wg-quick up failed.',
                ]);
            }

            return Http::response([], 404);
        });

        $this->actingAs($this->admin)
            ->postJson(route('cloud-accounts.connectivity.execute', $this->account), [
                'command' => $step['command'],
                'step' => 18,
            ])
            ->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('error', 'WireGuard configuration was captured, but automatic activation failed. Open Tunnel health to retire conflicting interfaces and retry.')
            ->assertJsonPath('stderr', 'wg-quick up failed.');

        $this->account->refresh();
        $this->assertSame('wg'.$this->account->id, $this->account->connectivity_state['wg_interface']);
        $this->assertStringContainsString('198.51.100.70:51820', $this->account->connectivity_state['host_wg_config']);
    }

    public function test_connectivity_page_can_provision_worker_ssh_key_without_receiving_private_material(): void
    {
        Http::fake([
            '*/v1/automation/ssh-key' => Http::response([
                'configured' => true,
                'fingerprint' => 'SHA256:new-key',
                'message' => 'Automation SSH keypair is ready.',
            ]),
        ]);

        $this->actingAs($this->admin)
            ->post(route('cloud-accounts.connectivity.automation-ssh-key', $this->account))
            ->assertRedirect(route('cloud-accounts.connectivity', [$this->account, $this->account->provider]))
            ->assertSessionHas('success');

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/v1/automation/ssh-key'));
    }

    public function test_gateway_subnet_is_filtered_from_vm_placement_options(): void
    {
        Http::fake([
            '*/v1/capabilities/subnets' => Http::response([
                'subnets' => [
                    ['id' => '/subnets/GatewaySubnet', 'name' => 'GatewaySubnet'],
                    ['id' => '/subnets/default', 'name' => 'default'],
                ],
            ]),
        ]);

        $subnets = app(CloudWorker::class)->listSubnets($this->account);

        $this->assertSame(['default'], array_column($subnets, 'name'));
    }

    public function test_failed_subnet_lookup_is_not_returned_as_an_empty_list(): void
    {
        Http::fake([
            '*/v1/capabilities/subnets' => Http::response([
                'ok' => false, 'subnets' => [], 'error' => 'AWS AccessDenied',
            ]),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('AWS AccessDenied');
        app(CloudWorker::class)->listSubnets($this->account);
    }

    public function test_failed_security_group_lookup_is_not_returned_as_an_empty_list(): void
    {
        Http::fake([
            '*/v1/capabilities/security-groups' => Http::response([
                'ok' => false, 'security_groups' => [], 'error' => 'AWS AccessDenied',
            ]),
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('AWS AccessDenied');
        app(CloudWorker::class)->listSecurityGroups($this->account);
    }

    public function test_unplanned_verification_command_is_still_rejected(): void
    {
        Http::fake();

        $this->actingAs($this->admin)
            ->postJson(route('cloud-accounts.connectivity.execute', $this->account), [
                'command' => 'python3 -c "print(1)"',
                'step' => 999,
            ])
            ->assertForbidden()
            ->assertJsonPath('error', 'Command does not match the current provisioning plan.');

        Http::assertNothingSent();
    }

    private function configureAwsAccountWithCapturedTunnel(): void
    {
        $this->account->update([
            'provider' => 'aws',
            'tenant_id' => null,
            'subscription_id' => null,
            'client_id' => null,
            'credentials' => null,
            'settings' => [
                'aws_account_id' => '123456789012',
                'aws_default_region' => 'eu-west-2',
                'aws_role_arn' => 'arn:aws:iam::123456789012:role/intelliconops-worker',
                'aws_trust_anchor_arn' => 'arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/anchor-id',
                'aws_profile_arn' => 'arn:aws:rolesanywhere:eu-west-2:123456789012:profile/profile-id',
                'connectivity_mode' => 'aws-vpc',
                'connectivity_config' => [
                    'aws_region' => 'eu-west-2',
                    'aws_vpc_id' => 'vpc-test',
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
                'connectivity_state' => [
                    'provisioned' => true,
                    'wg_interface' => 'wg'.$this->account->id,
                    'host_wg_config' => "[Interface]\nAddress = 10.99.1.1/32\nPrivateKey = saved-private-key\n\n[Peer]\nPublicKey = new-router-key\nEndpoint = 198.51.100.70:51820\nAllowedIPs = 10.1.0.0/16, 10.99.1.2/32\nPersistentKeepalive = 25",
                ],
            ],
        ]);
    }
}
