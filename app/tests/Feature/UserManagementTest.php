<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private Role $administratorRole;

    private Role $viewerRole;

    private User $administrator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administratorRole = Role::where('name', 'administrator')->firstOrFail();
        $this->viewerRole = Role::where('name', 'vm_viewer')->firstOrFail();
        $this->administrator = User::factory()->create(['role_id' => $this->administratorRole->id]);
    }

    public function test_only_administrators_can_manage_users(): void
    {
        $viewer = User::factory()->create(['role_id' => $this->viewerRole->id]);

        $this->actingAs($viewer)->get(route('users.index'))->assertForbidden();
        $this->actingAs($this->administrator)->get(route('users.index'))->assertOk();
    }

    public function test_administrator_can_create_and_invite_a_local_user_with_access_assignments(): void
    {
        Notification::fake();
        $groupRole = $this->role('cost-auditor', ['costs.view']);
        $group = $this->group('finance-auditors', $groupRole);

        $this->actingAs($this->administrator)->post(route('users.store'), [
            'name' => 'New Operator',
            'email' => 'New.Operator@example.test',
            'role_id' => $this->viewerRole->id,
            'rbac_group_ids' => [$group->id],
            'can_use_break_glass' => '1',
        ])->assertRedirect();

        $user = User::where('email', 'new.operator@example.test')->firstOrFail();
        $this->assertTrue($user->active);
        $this->assertTrue($user->can_use_break_glass);
        $this->assertTrue($user->rbacGroups->contains($group));
        $this->assertTrue($user->hasPermission('costs.view'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.created', 'auditable_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.invitation_requested', 'auditable_id' => $user->id]);
        Notification::assertSentTo($user, ResetPasswordNotification::class);
    }

    public function test_log_mailer_defers_delivery_and_allows_an_administrator_to_generate_a_one_time_link(): void
    {
        Notification::fake();
        config(['mail.default' => 'log']);

        $response = $this->actingAs($this->administrator)->post(route('users.store'), [
            'name' => 'Pilot Viewer',
            'email' => 'pilot.viewer@example.test',
            'role_id' => $this->viewerRole->id,
        ]);

        $user = User::where('email', 'pilot.viewer@example.test')->firstOrFail();
        $response
            ->assertRedirect(route('users.show', $user))
            ->assertSessionHas('warning');
        Notification::assertNothingSent();
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.invitation_deferred',
            'auditable_id' => $user->id,
        ]);

        $this->actingAs($this->administrator)
            ->post(route('users.invitation-link', $user))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('One-time setup link')
            ->assertSee('pilot.viewer%40example.test', false);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.invitation_link_created',
            'auditable_id' => $user->id,
        ]);
    }

    public function test_manual_invitation_links_remain_administrator_only(): void
    {
        config(['mail.default' => 'log']);
        $viewer = User::factory()->create(['role_id' => $this->viewerRole->id]);
        $target = User::factory()->create(['role_id' => $this->viewerRole->id]);

        $this->actingAs($viewer)
            ->post(route('users.invitation-link', $target))
            ->assertForbidden();
    }

    public function test_administrator_can_update_local_identity_role_and_group_memberships(): void
    {
        $ownerRole = Role::where('name', 'vm_owner')->firstOrFail();
        $groupRole = $this->role('job-auditor', ['jobs.view_any']);
        $group = $this->group('job-auditors', $groupRole);
        $user = User::factory()->create(['role_id' => $this->viewerRole->id]);

        $this->actingAs($this->administrator)->put(route('users.update', $user), [
            'name' => 'Updated User',
            'email' => 'updated@example.test',
            'role_id' => $ownerRole->id,
            'rbac_group_ids' => [$group->id],
        ])->assertRedirect(route('users.show', $user));

        $user->refresh();
        $this->assertSame('Updated User', $user->name);
        $this->assertSame('updated@example.test', $user->email);
        $this->assertSame($ownerRole->id, $user->role_id);
        $this->assertTrue($user->rbacGroups->contains($group));
        $this->assertTrue($user->hasPermission('jobs.view_any'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.access_updated', 'auditable_id' => $user->id]);

        $this->actingAs($this->administrator)->get(route('users.show', $user))
            ->assertOk()
            ->assertSee('Effective permissions')
            ->assertSee('Job Auditor');
    }

    public function test_oidc_identity_fields_and_passwords_remain_provider_managed(): void
    {
        $oidcUser = User::factory()->create([
            'name' => 'OIDC Name',
            'email' => 'oidc@example.test',
            'role_id' => $this->viewerRole->id,
            'oidc_provider' => 'oidc',
            'oidc_id' => 'subject-123',
        ]);

        $this->actingAs($this->administrator)->put(route('users.update', $oidcUser), [
            'name' => 'Tampered Name',
            'email' => 'tampered@example.test',
            'role_id' => $this->viewerRole->id,
            'rbac_group_ids' => [],
        ])->assertRedirect();

        $oidcUser->refresh();
        $this->assertSame('OIDC Name', $oidcUser->name);
        $this->assertSame('oidc@example.test', $oidcUser->email);

        $this->actingAs($this->administrator)
            ->post(route('users.password-reset', $oidcUser))
            ->assertSessionHasErrors('password');
    }

    public function test_final_active_administrator_cannot_be_demoted_or_lose_its_admin_group(): void
    {
        $this->actingAs($this->administrator)->put(route('users.update', $this->administrator), [
            'name' => $this->administrator->name,
            'email' => $this->administrator->email,
            'role_id' => $this->viewerRole->id,
            'rbac_group_ids' => [],
        ])->assertSessionHasErrors('administrator');
        $this->assertSame($this->administratorRole->id, $this->administrator->fresh()->role_id);

        $groupAdmin = User::factory()->create(['role_id' => $this->viewerRole->id]);
        $adminGroup = $this->group('delegated-admins', $this->administratorRole);
        $adminGroup->users()->attach($groupAdmin);
        $this->administrator->update(['active' => false]);

        $this->actingAs($groupAdmin)->post(route('rbac-groups.toggle', $adminGroup))
            ->assertSessionHasErrors('administrator');
        $this->assertTrue($adminGroup->fresh()->is_active);
    }

    public function test_deactivation_revokes_sessions_tokens_and_remember_credentials(): void
    {
        $target = User::factory()->create([
            'role_id' => $this->administratorRole->id,
            'remember_token' => 'old-remember-token',
        ]);
        $token = $target->apiTokens()->create([
            'name' => 'automation',
            'token' => ApiToken::hashToken('raw-token'),
            'permissions' => ['*'],
        ]);
        DB::table('sessions')->insert([
            'id' => 'target-session',
            'user_id' => $target->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'payload' => 'test',
            'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($this->administrator)->post(route('users.toggle', $target))->assertRedirect();

        $target->refresh();
        $this->assertFalse($target->active);
        $this->assertNotSame('old-remember-token', $target->remember_token);
        $this->assertDatabaseMissing('api_tokens', ['id' => $token->id]);
        $this->assertDatabaseMissing('sessions', ['id' => 'target-session']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.deactivated', 'auditable_id' => $target->id]);
        $this->actingAs($target)->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_local_user_can_complete_one_time_password_setup(): void
    {
        $user = User::factory()->unverified()->create(['role_id' => $this->viewerRole->id]);
        $token = Password::createToken($user);

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => $user->email,
            'password' => 'A-stronger-password-123!',
            'password_confirmation' => 'A-stronger-password-123!',
        ])->assertRedirect(route('login'));

        $user->refresh();
        $this->assertTrue(Hash::check('A-stronger-password-123!', $user->password));
        $this->assertNotNull($user->email_verified_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.password_reset_completed', 'auditable_id' => $user->id]);
    }

    private function role(string $name, array $permissions): Role
    {
        return Role::create([
            'name' => $name,
            'label' => (string) str($name)->replace('-', ' ')->title(),
            'permissions' => $permissions,
            'is_system' => false,
        ]);
    }

    private function group(string $slug, Role $role): RbacGroup
    {
        return RbacGroup::create([
            'name' => (string) str($slug)->replace('-', ' ')->title(),
            'slug' => $slug,
            'role_id' => $role->id,
            'is_active' => true,
        ]);
    }
}
