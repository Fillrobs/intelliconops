<?php

namespace Tests\Feature;

use App\Models\PermissionElevation;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PermissionElevationTest extends TestCase
{
    use RefreshDatabase;

    private Role $administratorRole;

    private Role $viewerRole;

    private Role $ownerRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administratorRole = Role::where('name', 'administrator')->firstOrFail();
        $this->viewerRole = Role::where('name', 'vm_viewer')->firstOrFail();
        $this->ownerRole = Role::where('name', 'vm_owner')->firstOrFail();
    }

    public function test_user_can_request_a_higher_role_with_an_immutable_snapshot(): void
    {
        $requester = $this->user($this->viewerRole);
        $approver = $this->user($this->viewerRole, approver: true);

        $this->actingAs($requester)->post(route('elevations.store'), [
            'requested_role_id' => $this->ownerRole->id,
            'duration_minutes' => 60,
            'justification' => 'Need to restart a production VM during an approved change.',
        ])->assertRedirect();

        $elevation = PermissionElevation::firstOrFail();
        $this->assertSame(PermissionElevation::STATUS_PENDING, $elevation->status);
        $this->assertSame($this->ownerRole->permissions, $elevation->permissions_snapshot);
        $this->assertDatabaseHas('audit_logs', ['action' => 'elevation.requested', 'auditable_id' => $elevation->id]);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $approver->id,
            'type' => 'elevation.requested',
        ]);

        $this->ownerRole->update(['permissions' => ['health.view']]);
        $this->assertNotSame($this->ownerRole->fresh()->permissions, $elevation->fresh()->permissions_snapshot);
    }

    public function test_only_a_designated_approver_can_approve_and_the_grant_is_immediate(): void
    {
        $requester = $this->user($this->viewerRole);
        $ordinaryUser = $this->user($this->viewerRole);
        $approver = $this->user($this->viewerRole, approver: true);
        $elevation = $this->pending($requester, $this->ownerRole);

        $this->actingAs($ordinaryUser)->post(route('elevations.approve', $elevation))->assertForbidden();
        $requester->forceFill(['is_elevation_approver' => true])->save();
        $this->actingAs($requester)->post(route('elevations.approve', $elevation))->assertForbidden();

        $this->actingAs($approver)->post(route('elevations.approve', $elevation), [
            'decision_note' => 'Approved for change window CHG-123.',
        ])->assertRedirect();

        $elevation->refresh();
        $this->assertSame(PermissionElevation::STATUS_APPROVED, $elevation->status);
        $this->assertSame($approver->id, $elevation->approved_by_user_id);
        $this->assertNotNull($elevation->expires_at);
        $requester->refresh();
        $this->assertTrue($requester->hasPermission('virtual_machines.manage'));
        $this->assertNotNull(collect($requester->permissionResolution()['sources'])->firstWhere('type', 'jit_elevation'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'elevation.approved', 'auditable_id' => $elevation->id]);
    }

    public function test_rejection_requires_a_reason_and_never_grants_permissions(): void
    {
        $requester = $this->user($this->viewerRole);
        $approver = $this->user($this->viewerRole, approver: true);
        $elevation = $this->pending($requester, $this->ownerRole);

        $this->actingAs($approver)->post(route('elevations.reject', $elevation), [
            'decision_note' => '',
        ])->assertSessionHasErrors('decision_note');

        $this->actingAs($approver)->post(route('elevations.reject', $elevation), [
            'decision_note' => 'Use the standard operations workflow instead.',
        ])->assertRedirect();

        $this->assertSame(PermissionElevation::STATUS_REJECTED, $elevation->fresh()->status);
        $this->assertFalse($requester->fresh()->hasPermission('virtual_machines.manage'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'elevation.rejected', 'auditable_id' => $elevation->id]);
    }

    public function test_expired_grant_stops_authorizing_before_cleanup_command_runs(): void
    {
        $requester = $this->user($this->viewerRole);
        $elevation = PermissionElevation::create([
            'requester_user_id' => $requester->id,
            'requested_role_id' => $this->ownerRole->id,
            'approved_by_user_id' => $this->user($this->viewerRole, approver: true)->id,
            'status' => PermissionElevation::STATUS_APPROVED,
            'justification' => 'Approved test elevation.',
            'duration_minutes' => 15,
            'permissions_snapshot' => $this->ownerRole->permissions,
            'approved_at' => now()->subMinutes(20),
            'expires_at' => now()->subMinutes(5),
        ]);

        $this->assertFalse($requester->fresh()->hasPermission('virtual_machines.manage'));
        $this->artisan('intelliconops:expire-elevations')->assertSuccessful();
        $this->assertSame(PermissionElevation::STATUS_EXPIRED, $elevation->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'elevation.expired', 'auditable_id' => $elevation->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $requester->id, 'type' => 'elevation.expired']);
    }

    public function test_requester_can_revoke_active_access_early(): void
    {
        $requester = $this->user($this->viewerRole);
        $elevation = PermissionElevation::create([
            'requester_user_id' => $requester->id,
            'requested_role_id' => $this->ownerRole->id,
            'approved_by_user_id' => $this->user($this->viewerRole, approver: true)->id,
            'status' => PermissionElevation::STATUS_APPROVED,
            'justification' => 'Temporary operational access.',
            'duration_minutes' => 60,
            'permissions_snapshot' => $this->ownerRole->permissions,
            'approved_at' => now(),
            'expires_at' => now()->addHour(),
        ]);
        $this->assertTrue($requester->fresh()->hasPermission('virtual_machines.manage'));

        $this->actingAs($requester)->post(route('elevations.revoke', $elevation))->assertRedirect();

        $this->assertSame(PermissionElevation::STATUS_REVOKED, $elevation->fresh()->status);
        $this->assertFalse($requester->fresh()->hasPermission('virtual_machines.manage'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'elevation.revoked', 'auditable_id' => $elevation->id]);
    }

    public function test_temporary_administrator_cannot_remove_the_final_permanent_administrator(): void
    {
        $permanentAdmin = $this->user($this->administratorRole);
        $jitAdmin = $this->user($this->viewerRole);
        PermissionElevation::create([
            'requester_user_id' => $jitAdmin->id,
            'requested_role_id' => $this->administratorRole->id,
            'approved_by_user_id' => $permanentAdmin->id,
            'status' => PermissionElevation::STATUS_APPROVED,
            'justification' => 'Emergency administration.',
            'duration_minutes' => 30,
            'permissions_snapshot' => ['*'],
            'approved_at' => now(),
            'expires_at' => now()->addMinutes(30),
        ]);
        $this->assertTrue($jitAdmin->fresh()->hasPermission('*'));

        $this->actingAs($jitAdmin)->post(route('users.toggle', $permanentAdmin))
            ->assertSessionHasErrors('administrator');

        $this->assertTrue($permanentAdmin->fresh()->active);
    }

    private function user(Role $role, bool $approver = false): User
    {
        return User::factory()->create([
            'role_id' => $role->id,
            'is_elevation_approver' => $approver,
        ]);
    }

    private function pending(User $requester, Role $role): PermissionElevation
    {
        return PermissionElevation::create([
            'requester_user_id' => $requester->id,
            'requested_role_id' => $role->id,
            'status' => PermissionElevation::STATUS_PENDING,
            'justification' => 'Need temporary access for an approved operational change.',
            'duration_minutes' => 60,
            'permissions_snapshot' => $role->permissions,
        ]);
    }
}
