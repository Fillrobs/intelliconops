<?php

namespace Tests\Unit;

use App\Services\AiDay2PlanValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AiDay2PlanValidatorTest extends TestCase
{
    private AiDay2PlanValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new AiDay2PlanValidator;
    }

    public function test_it_normalises_legacy_diagnostics_and_ignores_model_risk_understatement(): void
    {
        $plan = $this->validator->validate([
            'summary' => 'Inspect disk and patch the VM',
            'risk_level' => 'low',
            'operations' => [
                ['engine' => 'ansible', 'action' => 'shell_command', 'description' => 'Disk usage', 'spec' => ['shell' => 'df -h']],
                ['engine' => 'ansible', 'action' => 'apt_upgrade', 'description' => 'Patch packages', 'spec' => ['upgrade' => 'safe']],
            ],
            'verification' => [],
        ], $this->context());

        $this->assertSame('diagnostic_command', $plan['operations'][0]['action']);
        $this->assertSame(['df', '-h'], $plan['operations'][0]['spec']['argv']);
        $this->assertSame('medium', $plan['risk_level']);
        $this->assertTrue($plan['requires_approval']);
    }

    public function test_internet_ssh_ingress_is_high_risk(): void
    {
        $plan = $this->validator->validate([
            'summary' => 'Expose SSH',
            'risk_level' => 'low',
            'operations' => [[
                'engine' => 'opentofu', 'action' => 'network_security_change', 'description' => 'Allow SSH',
                'spec' => ['protocol' => 'tcp', 'port' => 22, 'source_cidrs' => ['0.0.0.0/0']],
            ]],
            'verification' => [],
        ], $this->context());

        $this->assertSame('high', $plan['risk_level']);
        $this->assertSame(['sg-test'], $plan['operations'][0]['spec']['security_group_ids']);
    }

    public function test_it_accepts_controlled_vm_fact_collection_and_safe_file_verification(): void
    {
        $plan = $this->validator->validate([
            'summary' => 'Collect VM details into JSON',
            'operations' => [[
                'engine' => 'ansible',
                'action' => 'collect_vm_stats',
                'description' => 'Write the VM facts file',
                'spec' => ['filename' => 'vm_stats.json'],
            ]],
            'verification' => [[
                'type' => 'artifact',
                'description' => 'Confirm the facts artifact exists',
                'spec' => ['filename' => 'vm_stats.json'],
            ]],
        ], $this->context());

        $this->assertSame('collect_vm_stats', $plan['operations'][0]['action']);
        $this->assertSame('vm_stats.json', $plan['operations'][0]['spec']['filename']);
        $this->assertSame('artifact', $plan['verification'][0]['type']);
        $this->assertSame('diagnostic', $plan['mode']);
    }

    #[DataProvider('unsafePlans')]
    public function test_it_rejects_uncontrolled_input(array $operation): void
    {
        $this->expectException(RuntimeException::class);
        $this->validator->validate([
            'summary' => 'Unsafe request',
            'operations' => [$operation],
            'verification' => [],
        ], $this->context());
    }

    public static function unsafePlans(): array
    {
        return [
            'shell operator' => [[
                'engine' => 'ansible', 'action' => 'diagnostic_command', 'description' => 'Unsafe',
                'spec' => ['shell' => 'df -h; rm -rf /'],
            ]],
            'unapproved binary' => [[
                'engine' => 'ansible', 'action' => 'diagnostic_command', 'description' => 'Unsafe',
                'spec' => ['argv' => ['bash', '-c', 'id']],
            ]],
            'mutating systemctl command' => [[
                'engine' => 'ansible', 'action' => 'diagnostic_command', 'description' => 'Unsafe',
                'spec' => ['argv' => ['systemctl', 'stop', 'ssh']],
            ]],
            'unsafe test expression' => [[
                'engine' => 'ansible', 'action' => 'diagnostic_command', 'description' => 'Unsafe',
                'spec' => ['argv' => ['test', '!', '-f', '/tmp/vm_stats.json']],
            ]],
            'protected path' => [[
                'engine' => 'ansible', 'action' => 'create_file', 'description' => 'Unsafe',
                'spec' => ['path' => '/etc/shadow', 'content' => 'x'],
            ]],
            'artifact path instead of filename' => [[
                'engine' => 'ansible', 'action' => 'collect_vm_stats', 'description' => 'Unsafe',
                'spec' => ['filename' => '../../vm_stats.json'],
            ]],
            'artifact double extension' => [[
                'engine' => 'ansible', 'action' => 'collect_vm_stats', 'description' => 'Unsafe',
                'spec' => ['filename' => 'vm_stats.json.html'],
            ]],
            'wrong engine' => [[
                'engine' => 'ansible', 'action' => 'network_security_change', 'description' => 'Unsafe',
                'spec' => ['port' => 80, 'source_cidrs' => ['0.0.0.0/0']],
            ]],
        ];
    }

    private function context(): array
    {
        return [
            'private_ip' => '10.20.0.8',
            'public_ip' => '192.0.2.8',
            'existing_network' => ['security_group_ids' => ['sg-test']],
        ];
    }
}
