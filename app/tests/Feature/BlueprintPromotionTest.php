<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Models\CataloguePromotionBatch;
use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowSecret;
use App\Services\BlueprintWorkflowValidator;
use App\Services\Promotion\BlueprintPromotionArtifact;
use App\Services\Promotion\BlueprintPromotionImporter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class BlueprintPromotionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('promotion.require_signature', false);
        config()->set('promotion.signing_private_key', null);
        config()->set('promotion.signing_public_key', null);
    }

    public function test_export_is_allowlisted_secret_scanned_and_round_trips_through_inspection(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('portable-nginx', $admin);
        CloudAccount::create([
            'name' => 'must-not-export',
            'provider' => 'azure',
            'tenant_id' => 'tenant-sensitive-identifier',
            'client_id' => 'client-sensitive-identifier',
            'credentials' => ['client_secret' => 'never-export-this-value'],
            'settings' => ['connectivity_config' => ['private_key' => 'never-export-this-setting']],
            'enabled' => true,
            'created_by' => $admin->id,
        ]);

        $artifact = app(BlueprintPromotionArtifact::class)->export(['portable-nginx'], 'test-run');
        $report = app(BlueprintPromotionArtifact::class)->inspect($artifact);
        $encoded = json_encode($artifact, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $report['blueprints']);
        $this->assertSame(1, $report['versions']);
        $this->assertFalse($report['signed']);
        $this->assertStringNotContainsString('never-export', $encoded);
        $this->assertStringNotContainsString('tenant-sensitive', $encoded);
        $this->assertStringNotContainsString('cloud_accounts', $encoded);
        $this->assertSame(['kind', 'natural_key', 'checksum', 'record'], array_keys($artifact['items'][0]));
    }

    public function test_export_rejects_secret_material_nested_in_a_blueprint(): void
    {
        $admin = $this->administrator();
        $blueprint = $this->publishedBlueprint('unsafe-nginx', $admin);
        $blueprint->update(['description' => 'client_secret=definitely-not-allowed-value']);

        $this->expectException(ValidationException::class);
        app(BlueprintPromotionArtifact::class)->export(['unsafe-nginx']);
    }

    public function test_signed_artifact_is_verified_and_tampering_is_rejected(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('signed-nginx', $admin);
        $keypair = sodium_crypto_sign_seed_keypair(str_repeat('s', SODIUM_CRYPTO_SIGN_SEEDBYTES));
        config()->set('promotion.signing_private_key', base64_encode(sodium_crypto_sign_secretkey($keypair)));
        config()->set('promotion.signing_public_key', base64_encode(sodium_crypto_sign_publickey($keypair)));
        config()->set('promotion.require_signature', true);

        $artifact = app(BlueprintPromotionArtifact::class)->export(['signed-nginx']);
        $this->assertTrue(app(BlueprintPromotionArtifact::class)->inspect($artifact)['signed']);

        $artifact['exporter']['identity'] = 'tampered';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('signature verification failed');
        app(BlueprintPromotionArtifact::class)->inspect($artifact);
    }

    public function test_required_signature_fails_closed_when_export_has_no_signing_key(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('unsigned-nginx', $admin);
        config()->set('promotion.require_signature', true);

        $artifact = app(BlueprintPromotionArtifact::class)->export(['unsigned-nginx']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('signature is required');
        app(BlueprintPromotionArtifact::class)->inspect($artifact);
    }

    public function test_dry_run_is_complete_and_does_not_write(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('planned-nginx', $admin);
        $artifact = app(BlueprintPromotionArtifact::class)->export(['planned-nginx']);
        Blueprint::query()->delete();

        $plan = app(BlueprintPromotionImporter::class)->plan($artifact);

        $this->assertSame(1, $plan['counts']['create']);
        $this->assertSame(1, $plan['counts']['versions_create']);
        $this->assertSame(1, $plan['expected_catalogue_projection']['concepts_created']);
        $this->assertDatabaseCount('blueprints', 0);
        $this->assertDatabaseCount('catalogue_promotion_batches', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'catalogue.promotion_applied']);
    }

    public function test_apply_is_transactional_attributed_and_idempotent_for_catalogue_rows(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('imported-nginx', $admin);
        $artifact = app(BlueprintPromotionArtifact::class)->export(['imported-nginx']);
        Blueprint::query()->delete();

        $first = app(BlueprintPromotionImporter::class)->apply($artifact, $admin);
        $historicTimestamp = now()->subDay()->startOfSecond();
        Blueprint::query()->where('name', 'imported-nginx')->update(['updated_at' => $historicTimestamp]);
        $second = app(BlueprintPromotionImporter::class)->apply($artifact, $admin);

        $this->assertDatabaseCount('blueprints', 1);
        $this->assertDatabaseCount('blueprint_versions', 1);
        $imported = Blueprint::where('name', 'imported-nginx')->firstOrFail();
        $this->assertTrue($imported->catalogue_review_required);
        $this->assertNull($imported->requestableVersion());
        $this->assertNotNull($imported->versions()->firstOrFail()->source_bundle);
        $this->assertDatabaseCount('catalogue_promotion_batches', 2);
        $this->assertTrue(Blueprint::query()->where('name', 'imported-nginx')->firstOrFail()->updated_at->equalTo($historicTimestamp));
        $this->assertSame(1, $first['plan']['counts']['create']);
        $this->assertSame(1, $second['plan']['counts']['unchanged']);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'catalogue.promotion_applied',
            'auditable_type' => CataloguePromotionBatch::class,
            'auditable_id' => (string) $first['batch']->id,
            'user_id' => $admin->id,
        ]);
        $audit = DB::table('audit_logs')->where('auditable_id', $first['batch']->id)->where('action', 'catalogue.promotion_applied')->first();
        $this->assertStringNotContainsString('workflow_definition', (string) $audit->after);
        $this->assertStringNotContainsString('schema', (string) $audit->after);
    }

    public function test_publication_timestamp_differences_do_not_create_immutable_content_conflicts(): void
    {
        $admin = $this->administrator();
        $blueprint = $this->publishedBlueprint('timestamp-nginx', $admin);
        $artifact = app(BlueprintPromotionArtifact::class)->export(['timestamp-nginx']);
        $blueprint->versions()->firstOrFail()->update(['published_at' => now()->subDay()]);

        $plan = app(BlueprintPromotionImporter::class)->plan($artifact);

        $this->assertSame(1, $plan['counts']['unchanged']);
        $this->assertSame(0, $plan['counts']['conflict']);
    }

    public function test_apply_requires_destination_owned_vault_values_without_exporting_them(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('vault-nginx', $admin, withVaultReference: true);
        $artifact = app(BlueprintPromotionArtifact::class)->export(['vault-nginx']);
        $encoded = json_encode($artifact, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('vault://DATABASE_PASSWORD', $encoded);
        $this->assertStringNotContainsString('destination-only-value', $encoded);
        Blueprint::query()->delete();

        try {
            app(BlueprintPromotionImporter::class)->apply($artifact, $admin);
            $this->fail('Promotion applied without its destination vault dependency.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('DATABASE_PASSWORD', $exception->getMessage());
        }

        WorkflowSecret::create([
            'name' => 'DATABASE_PASSWORD',
            'label' => 'Production database password',
            'type' => 'password',
            'purpose' => 'Destination-owned test value.',
            'value' => 'destination-only-value',
            'version' => 1,
            'active' => true,
            'created_by' => $admin->id,
        ]);
        app(BlueprintPromotionImporter::class)->apply($artifact, $admin);

        $this->assertDatabaseHas('blueprints', ['name' => 'vault-nginx']);
    }

    public function test_apply_refuses_immutable_version_conflicts_without_partial_writes(): void
    {
        $admin = $this->administrator();
        $source = $this->publishedBlueprint('conflicted-nginx', $admin);
        $artifact = app(BlueprintPromotionArtifact::class)->export(['conflicted-nginx']);
        $source->versions()->firstOrFail()->update(['change_log' => 'Different immutable content']);

        try {
            app(BlueprintPromotionImporter::class)->apply($artifact, $admin);
            $this->fail('Conflicting promotion was applied.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('conflicts', $exception->getMessage());
        }

        $this->assertSame(1, Blueprint::query()->where('name', 'conflicted-nginx')->count());
        $this->assertSame(1, $source->versions()->count());
        $this->assertDatabaseCount('catalogue_promotion_batches', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'catalogue.promotion_applied']);
    }

    public function test_apply_requires_the_catalogue_promotion_permission(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('restricted-nginx', $admin);
        $artifact = app(BlueprintPromotionArtifact::class)->export(['restricted-nginx']);
        Blueprint::query()->delete();
        $viewer = User::factory()->create();

        $this->expectException(AuthorizationException::class);
        app(BlueprintPromotionImporter::class)->apply($artifact, $viewer);
    }

    public function test_concurrent_promotions_are_refused_by_the_cross_process_lock(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('locked-nginx', $admin);
        $artifact = app(BlueprintPromotionArtifact::class)->export(['locked-nginx']);
        $lock = Cache::lock('intelliconops:catalogue-promotion', 60);
        $this->assertTrue($lock->get());

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('already in progress');
            app(BlueprintPromotionImporter::class)->apply($artifact, $admin);
        } finally {
            $lock->release();
        }
    }

    public function test_production_release_binding_rejects_an_artifact_for_another_release(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('release-bound-nginx', $admin);
        config()->set('app.release_sha', str_repeat('a', 40));
        $artifact = app(BlueprintPromotionArtifact::class)->export(
            ['release-bound-nginx'],
            destinationRelease: str_repeat('b', 40),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('destination runs');
        app(BlueprintPromotionImporter::class)->plan($artifact);
    }

    public function test_unknown_properties_and_payload_tampering_are_rejected(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('tamper-nginx', $admin);
        $artifact = app(BlueprintPromotionArtifact::class)->export(['tamper-nginx']);
        $artifact['items'][0]['record']['cloud_accounts'] = [['credentials' => 'forbidden']];

        $this->expectException(RuntimeException::class);
        app(BlueprintPromotionArtifact::class)->inspect($artifact);
    }

    public function test_dry_run_command_fails_early_with_a_sanitized_report_and_no_writes(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('gated-nginx', $admin, withVaultReference: true);
        $path = $this->artifactFile(['gated-nginx']);
        Blueprint::query()->delete();
        $viewer = User::factory()->create(['active' => true]);

        $exit = Artisan::call('promotion:import', [
            'file' => $path,
            '--owner' => $viewer->email,
            '--dry-run' => true,
            '--json' => true,
        ]);
        $output = Artisan::output();
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit);
        $this->assertSame('blocked', $report['result']);
        $this->assertSame(['DATABASE_PASSWORD'], $report['missing_vault_references']);
        $this->assertCount(2, $report['blockers']);
        $this->assertStringContainsString('DATABASE_PASSWORD', $report['blockers'][0]);
        $this->assertStringContainsString('catalogue.promote', $report['blockers'][1]);
        $this->assertSame('create', $report['actions'][0]['action']);
        $this->assertStringNotContainsString('playbook', $output);
        $this->assertStringNotContainsString('vault://', $output);
        $this->assertDatabaseCount('blueprints', 0);
        $this->assertDatabaseCount('catalogue_promotion_batches', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'catalogue.promotion_applied']);
    }

    public function test_apply_command_is_bound_to_the_reviewed_manifest_checksum(): void
    {
        $admin = $this->administrator();
        $this->publishedBlueprint('bound-nginx', $admin);
        $path = $this->artifactFile(['bound-nginx']);
        Blueprint::query()->delete();
        Artisan::call('promotion:inspect', ['file' => $path, '--json' => true]);
        $manifest = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['manifest_checksum'];
        $arguments = ['file' => $path, '--owner' => $admin->email, '--apply' => true, '--json' => true];

        $exit = Artisan::call('promotion:import', [...$arguments, '--expect-manifest' => str_repeat('0', 64)]);
        $refused = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit);
        $this->assertSame('blocked', $refused['result']);
        $this->assertSame($manifest, $refused['manifest_checksum']);
        $this->assertDatabaseCount('blueprints', 0);
        $this->assertDatabaseCount('catalogue_promotion_batches', 0);

        $exit = Artisan::call('promotion:import', [...$arguments, '--expect-manifest' => $manifest]);
        $applied = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exit);
        $this->assertSame('applied', $applied['result']);
        $this->assertDatabaseHas('blueprints', ['name' => 'bound-nginx']);
        $this->assertDatabaseHas('catalogue_promotion_batches', [
            'uuid' => $applied['batch_uuid'],
            'manifest_checksum' => $manifest,
        ]);
    }

    /** @param array<int, string> $names */
    private function artifactFile(array $names): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'promotion-test-');
        file_put_contents($path, json_encode(app(BlueprintPromotionArtifact::class)->export($names), JSON_THROW_ON_ERROR));
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('name', 'administrator')->firstOrFail()->id,
        ]);
    }

    private function publishedBlueprint(string $name, User $admin, bool $withVaultReference = false): Blueprint
    {
        $schema = [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string']],
            'required' => ['name'],
        ];
        $output = [
            'type' => 'object',
            'properties' => ['status' => ['type' => 'string']],
            'required' => ['status'],
            'additionalProperties' => false,
        ];
        $workflow = $withVaultReference ? [
            'version' => 1,
            'steps' => [[
                'key' => 'configure_database',
                'name' => 'Configure database',
                'type' => 'ansible',
                'depends_on' => [],
                'timeout_seconds' => 60,
                'retries' => 0,
                'on_failure' => 'fail',
                'config' => [
                    'playbook' => "---\n- hosts: all\n  tasks:\n    - ansible.builtin.debug:\n        msg: configured\n",
                    'secret_references' => ['database_password' => 'vault://DATABASE_PASSWORD'],
                ],
            ]],
        ] : null;
        $blueprint = Blueprint::create([
            'name' => $name,
            'label' => str($name)->headline()->toString(),
            'category' => 'Applications',
            'description' => 'Portable test Blueprint.',
            'version' => '1.0.0',
            'status' => 'published',
            'provider' => 'azure',
            'schema' => $schema,
            'output_schema' => $output,
            'defaults' => [],
            'ui_hints' => [],
            'day2_actions' => [],
            'workflow_definition' => $workflow,
            'maintenance_actions' => [],
            'requires_approval' => true,
            'icon' => 'bi-box',
            'sort_order' => 10,
        ]);
        $blueprint->versions()->create([
            'version' => '1.0.0',
            'status' => 'published',
            'schema' => $schema,
            'output_schema' => $output,
            'defaults' => [],
            'ui_hints' => [],
            'day2_actions' => [],
            'workflow_definition' => $workflow,
            'maintenance_actions' => [],
            'workflow_checksum' => $workflow ? app(BlueprintWorkflowValidator::class)->checksum($workflow) : null,
            'change_log' => 'Initial published version.',
            'created_by' => $admin->id,
            'published_at' => now(),
        ]);

        return $blueprint;
    }
}
