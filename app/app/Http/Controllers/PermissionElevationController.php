<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Models\PermissionElevation;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PermissionElevationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $myRequests = $user->elevationRequests()
            ->with(['requestedRole', 'approver'])
            ->latest()
            ->limit(50)
            ->get();

        $pendingApprovals = collect();
        if ($user->is_elevation_approver) {
            $pendingApprovals = PermissionElevation::with(['requester.role', 'requestedRole'])
                ->where('status', PermissionElevation::STATUS_PENDING)
                ->where('requester_user_id', '!=', $user->id)
                ->oldest()
                ->get();
        }

        $allRequests = collect();
        if ($user->hasPermission('*')) {
            $allRequests = PermissionElevation::with(['requester', 'requestedRole', 'approver'])
                ->latest()
                ->limit(100)
                ->get();
        }

        return view('elevations.index', [
            'availableRoles' => Role::orderBy('label')->get()
                ->filter(fn (Role $role) => $this->addsPermissions($user->effectivePermissions(), $role->permissions ?? [])),
            'myRequests' => $myRequests,
            'pendingApprovals' => $pendingApprovals,
            'allRequests' => $allRequests,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'requested_role_id' => ['required', 'exists:roles,id'],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:480'],
            'justification' => ['required', 'string', 'min:10', 'max:2000'],
        ]);
        $user = $request->user();
        $role = Role::findOrFail($data['requested_role_id']);
        $snapshot = array_values(array_unique($role->permissions ?? []));

        if (! $this->addsPermissions($user->effectivePermissions(), $snapshot)) {
            throw ValidationException::withMessages([
                'requested_role_id' => 'The selected role does not add permissions beyond your current effective access.',
            ]);
        }

        $approvers = User::where('active', true)
            ->where('is_elevation_approver', true)
            ->whereKeyNot($user->id)
            ->get();
        if ($approvers->isEmpty()) {
            throw ValidationException::withMessages([
                'requested_role_id' => 'No active designated elevation approver is available.',
            ]);
        }

        $elevation = DB::transaction(function () use ($data, $user, $role, $snapshot) {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $alreadyOpen = PermissionElevation::where('requester_user_id', $user->id)
                ->where(function ($query) {
                    $query->where('status', PermissionElevation::STATUS_PENDING)
                        ->orWhere(fn ($q) => $q
                            ->where('status', PermissionElevation::STATUS_APPROVED)
                            ->where('expires_at', '>', now()));
                })
                ->exists();

            if ($alreadyOpen) {
                throw ValidationException::withMessages([
                    'requested_role_id' => 'You already have a pending or active elevation request.',
                ]);
            }

            $elevation = PermissionElevation::create([
                'requester_user_id' => $user->id,
                'requested_role_id' => $role->id,
                'status' => PermissionElevation::STATUS_PENDING,
                'justification' => $data['justification'],
                'duration_minutes' => $data['duration_minutes'],
                'permissions_snapshot' => $snapshot,
            ]);
            Audit::record('elevation.requested', $elevation, null, $this->snapshot($elevation));

            return $elevation;
        });

        foreach ($approvers as $approver) {
            $this->notify(
                $approver,
                'elevation.requested',
                "Elevation requested by {$user->name}",
                "{$user->name} requested {$role->label} access for {$data['duration_minutes']} minutes.",
                $elevation,
                'warning',
            );
        }

        return back()->with('success', 'Elevation request submitted for approval.');
    }

    public function approve(Request $request, PermissionElevation $elevation)
    {
        $this->ensureApprover($request->user(), $elevation);
        $data = $request->validate(['decision_note' => ['nullable', 'string', 'max:1000']]);

        DB::transaction(function () use ($request, $elevation, $data) {
            $locked = PermissionElevation::whereKey($elevation->id)->lockForUpdate()->firstOrFail();
            $this->ensurePending($locked);
            abort_unless($locked->requester?->active, 409, 'The requester is inactive.');

            if (! $this->addsPermissions($locked->requester->effectivePermissions(), $locked->permissions_snapshot ?? [])) {
                throw ValidationException::withMessages([
                    'decision_note' => 'This request no longer adds permissions and cannot be approved.',
                ]);
            }

            $before = $this->snapshot($locked);
            $locked->update([
                'status' => PermissionElevation::STATUS_APPROVED,
                'approved_by_user_id' => $request->user()->id,
                'approved_at' => now(),
                'expires_at' => now()->addMinutes($locked->duration_minutes),
                'decision_note' => $data['decision_note'] ?? null,
            ]);
            Audit::record('elevation.approved', $locked, $before, $this->snapshot($locked->fresh()));
        });

        $elevation->refresh();
        $this->notify(
            $elevation->requester,
            'elevation.approved',
            'Temporary access approved',
            "Your {$elevation->requestedRole->label} elevation is active until {$elevation->expires_at->format('d M Y H:i')}.",
            $elevation,
            'success',
        );

        return back()->with('success', 'Elevation approved and activated.');
    }

    public function reject(Request $request, PermissionElevation $elevation)
    {
        $this->ensureApprover($request->user(), $elevation);
        $data = $request->validate(['decision_note' => ['required', 'string', 'min:3', 'max:1000']]);

        DB::transaction(function () use ($request, $elevation, $data) {
            $locked = PermissionElevation::whereKey($elevation->id)->lockForUpdate()->firstOrFail();
            $this->ensurePending($locked);
            $before = $this->snapshot($locked);
            $locked->update([
                'status' => PermissionElevation::STATUS_REJECTED,
                'approved_by_user_id' => $request->user()->id,
                'rejected_at' => now(),
                'decision_note' => $data['decision_note'],
            ]);
            Audit::record('elevation.rejected', $locked, $before, $this->snapshot($locked->fresh()));
        });

        $elevation->refresh();
        $this->notify(
            $elevation->requester,
            'elevation.rejected',
            'Temporary access request rejected',
            $elevation->decision_note,
            $elevation,
            'warning',
        );

        return back()->with('success', 'Elevation request rejected.');
    }

    public function revoke(Request $request, PermissionElevation $elevation)
    {
        $user = $request->user();
        abort_unless(
            $elevation->requester_user_id === $user->id || $user->hasPermission('*') || $user->is_elevation_approver,
            403,
        );
        $data = $request->validate(['decision_note' => ['nullable', 'string', 'max:1000']]);

        DB::transaction(function () use ($user, $elevation, $data) {
            $locked = PermissionElevation::whereKey($elevation->id)->lockForUpdate()->firstOrFail();
            abort_unless(
                $locked->status === PermissionElevation::STATUS_PENDING || $locked->isActive(),
                409,
                'This elevation is no longer pending or active.',
            );
            $before = $this->snapshot($locked);
            $locked->update([
                'status' => PermissionElevation::STATUS_REVOKED,
                'revoked_at' => now(),
                'decision_note' => $data['decision_note'] ?? ($locked->requester_user_id === $user->id ? 'Withdrawn by requester.' : 'Revoked by approver.'),
            ]);
            Audit::record('elevation.revoked', $locked, $before, $this->snapshot($locked->fresh()));
        });

        return back()->with('success', 'Elevation revoked.');
    }

    private function ensureApprover(User $user, PermissionElevation $elevation): void
    {
        abort_unless($user->active && $user->is_elevation_approver, 403);
        abort_if($elevation->requester_user_id === $user->id, 403, 'You cannot approve your own elevation request.');
    }

    private function ensurePending(PermissionElevation $elevation): void
    {
        abort_unless($elevation->status === PermissionElevation::STATUS_PENDING, 409, 'This request has already been decided.');
    }

    private function addsPermissions(array $current, array $requested): bool
    {
        if (in_array('*', $current, true)) {
            return false;
        }

        if (in_array('*', $requested, true)) {
            return true;
        }

        return array_diff($requested, $current) !== [];
    }

    private function snapshot(PermissionElevation $elevation): array
    {
        return [
            'requester_user_id' => $elevation->requester_user_id,
            'requested_role_id' => $elevation->requested_role_id,
            'approved_by_user_id' => $elevation->approved_by_user_id,
            'status' => $elevation->status,
            'duration_minutes' => $elevation->duration_minutes,
            'permissions_snapshot' => $elevation->permissions_snapshot,
            'justification' => $elevation->justification,
            'decision_note' => $elevation->decision_note,
            'approved_at' => $elevation->approved_at?->toIso8601String(),
            'expires_at' => $elevation->expires_at?->toIso8601String(),
            'rejected_at' => $elevation->rejected_at?->toIso8601String(),
            'revoked_at' => $elevation->revoked_at?->toIso8601String(),
        ];
    }

    private function notify(User $user, string $type, string $subject, ?string $body, PermissionElevation $elevation, string $level): void
    {
        Notification::create([
            'user_id' => $user->id,
            'type' => $type,
            'level' => $level,
            'subject' => $subject,
            'body' => $body,
            'context' => ['elevation_id' => $elevation->id],
            'action_url' => route('elevations.index'),
        ]);
    }
}
