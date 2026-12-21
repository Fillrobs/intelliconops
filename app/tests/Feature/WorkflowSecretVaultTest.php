<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Models\WorkflowSecret;
use App\Services\BlueprintWorkflowValidator;
use App\Services\WorkflowDraftAssistant;
use App\Services\WorkflowSecretResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class WorkflowSecretVaultTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_administrators_can_manage_the_vault(): void
    {
        $viewer = $this->user('vm_viewer');
        $admin = $this->user('administrator');

        $this->actingAs($viewer)->get(route('workflow-secrets.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('workflow-secrets.index'))
            ->assertOk()
            ->assertSee('Secrets vault')
            ->assertSee('Values are never displayed after submission.');
    }

    public function test_secret_is_encrypted_write_only_and_excluded_from_audit(): void
    {
        $admin = $this->user('administrator');
        $plaintext = 'unique-postgres-password-42!';

        $this->actingAs($admin)->post(route('workflow-secrets.store'), [
            'name' => 'postgres_admin_password',
            'label' => 'PostgreSQL administrator',
            'type' => 'password',
            'purpose' => 'Generated database services',
            'value' => $plaintext,
        ])->assertRedirect();

        $secret = WorkflowSecret::firstOrFail();
        $raw = DB::table('workflow_secrets')->where('id', $secret->id)->value('value');
        $this->assertSame('POSTGRES_ADMIN_PASSWORD', $secret->name);
        $this->assertSame($plaintext, $secret->value);
        $this->assertNotSame($plaintext, $raw);
        $this->assertStringNotContainsString($plaintext, $raw);
        $this->actingAs($admin)->get(route('workflow-secrets.index'))->assertDontSee($plaintext);
        $audit = DB::table('audit_logs')->where('action', 'workflow_secret.created')->first();
        $this->assertStringNotContainsString($plaintext, (string) $audit->after);
    }

    public function test_resolver_decrypts_available_secret_and_records_metadata_only(): void
    {
        $admin = $this->user('administrator');
        $secret = $this->secret($admin, 'POSTGRES_ADMIN_PASSWORD', 'resolved-value-123!');

        $this->actingAs($admin);
        $value = app(WorkflowSecretResolver::class)->resolve('vault://POSTGRES_ADMIN_PASSWORD');

        $this->assertSame('resolved-value-123!', $value);
        $secret->refresh();
        $this->assertSame(1, $secret->use_count);
        $this->assertNotNull($secret->last_used_at);
        $audit = DB::table('audit_logs')->where('action', 'workflow_secret.used')->first();
        $this->assertStringNotContainsString('resolved-value-123!', (string) $audit->after);
        $auditAfter = json_decode((string) $audit->after, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('vault://POSTGRES_ADMIN_PASSWORD', $auditAfter['reference']);
    }

    public function test_rotation_preserves_reference_and_revocation_stops_resolution(): void
    {
        $admin = $this->user('administrator');
        $secret = $this->secret($admin, 'SERVICE_TOKEN', 'original-token-value');

        $this->actingAs($admin)->put(route('workflow-secrets.rotate', $secret), [
            'value' => 'rotated-token-value',
        ])->assertRedirect();

        $secret->refresh();
        $this->assertSame(2, $secret->version);
        $this->assertSame('vault://SERVICE_TOKEN', $secret->reference());
        $this->assertSame('rotated-token-value', app(WorkflowSecretResolver::class)->resolve($secret->reference()));

        $this->actingAs($admin)->post(route('workflow-secrets.revoke', $secret))->assertRedirect();
        $this->expectException(RuntimeException::class);
        app(WorkflowSecretResolver::class)->resolve($secret->reference());
    }

    public function test_expired_secrets_and_unknown_reference_schemes_are_rejected(): void
    {
        $admin = $this->user('administrator');
        $secret = $this->secret($admin, 'EXPIRED_TOKEN', 'expired-token-value');
        $secret->update(['expires_at' => now()->subMinute()]);

        try {
            app(WorkflowSecretResolver::class)->resolve($secret->reference());
            $this->fail('Expired secret should not resolve.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('unavailable or expired', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        app(WorkflowSecretResolver::class)->resolve('file:///tmp/secret');
    }

    public function test_workflow_validator_accepts_vault_references_and_rejects_arbitrary_uris(): void
    {
        $workflow = app(WorkflowDraftAssistant::class)->generate('Build PostgreSQL.');
        $workflow['steps'][1]['config']['secret_references'] = [
            'postgres_admin_password' => 'vault://POSTGRES_ADMIN_PASSWORD',
        ];
        $this->assertSame($workflow, app(BlueprintWorkflowValidator::class)->validate($workflow));

        $workflow['steps'][1]['config']['secret_references']['postgres_admin_password'] = 'https://example.test/password';
        $this->expectException(ValidationException::class);
        app(BlueprintWorkflowValidator::class)->validate($workflow);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->firstOrFail()->id]);
    }

    private function secret(User $user, string $name, string $value): WorkflowSecret
    {
        return WorkflowSecret::create([
            'name' => $name,
            'label' => str($name)->replace('_', ' ')->title(),
            'type' => 'password',
            'purpose' => 'Test workflow secret',
            'value' => $value,
            'active' => true,
            'created_by' => $user->id,
            'rotated_by' => $user->id,
            'rotated_at' => now(),
        ]);
    }
}
