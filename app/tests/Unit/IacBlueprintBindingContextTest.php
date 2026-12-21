<?php

namespace Tests\Unit;

use App\Models\CloudAccount;
use App\Services\IacBlueprintBindingContext;
use Tests\TestCase;

class IacBlueprintBindingContextTest extends TestCase
{
    public function test_gcp_context_exposes_only_allowlisted_non_secret_connection_values(): void
    {
        $account = new CloudAccount([
            'provider' => 'gcp',
            'settings' => [
                'gcp_project_id' => 'Example-Project',
                'gcp_service_account_email' => 'WORKER@example-project.iam.gserviceaccount.com',
                'gcp_default_region' => 'us-central1',
                'gcp_disk_encryption_key' => 'projects/example-project/locations/europe-west2/keyRings/intelliconops/cryptoKeys/boot-disk',
            ],
            'credentials' => ['gcp_service_account_key' => 'must-not-leak'],
        ]);

        $context = app(IacBlueprintBindingContext::class)->for($account, ['region' => 'europe-west2']);

        $this->assertSame([
            'cloud_account' => [
                'project_id' => 'example-project',
                'service_account_email' => 'worker@example-project.iam.gserviceaccount.com',
                'zone' => 'europe-west2-a',
                'disk_encryption_key' => 'projects/example-project/locations/europe-west2/keyRings/intelliconops/cryptoKeys/boot-disk',
            ],
        ], $context);
        $this->assertStringNotContainsString('must-not-leak', json_encode($context));
    }

    public function test_non_gcp_context_does_not_expose_account_data(): void
    {
        $account = new CloudAccount(['provider' => 'azure', 'credentials' => ['client_secret' => 'must-not-leak']]);

        $this->assertSame([], app(IacBlueprintBindingContext::class)->for($account, ['region' => 'uksouth']));
    }

    public function test_aws_context_exposes_only_the_explicit_workload_security_group_and_key_pair(): void
    {
        $account = new CloudAccount([
            'provider' => 'aws',
            'settings' => [
                'aws_workload_security_group_id' => 'SG-0123456789ABCDEF0',
                'connectivity_config' => ['key_name' => 'intelliconops-key'],
            ],
            'credentials' => ['secret_access_key' => 'must-not-leak'],
        ]);

        $context = app(IacBlueprintBindingContext::class)->for($account, ['region' => 'eu-west-2']);

        $this->assertSame([
            'cloud_account' => [
                'workload_security_group_id' => 'sg-0123456789abcdef0',
                'key_name' => 'intelliconops-key',
            ],
        ], $context);
        $this->assertStringNotContainsString('must-not-leak', json_encode($context));
    }

    public function test_aws_context_rejects_reuse_of_a_known_router_security_group(): void
    {
        $account = new CloudAccount([
            'provider' => 'aws',
            'settings' => [
                'aws_workload_security_group_id' => 'sg-0123456789abcdef0',
                'connectivity_config' => [
                    'key_name' => 'intelliconops-key',
                    'router_security_group_id' => 'sg-0123456789abcdef0',
                ],
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must be separate from the WireGuard tunnel/router security group');
        app(IacBlueprintBindingContext::class)->for($account, ['region' => 'eu-west-2']);
    }
}
