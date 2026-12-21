<?php

namespace App\Http\Controllers;

use App\Models\PermissionElevation;
use App\Models\RbacGroup;
use App\Models\Role;
use App\Models\User;
use App\Support\AdministratorGuard;
use App\Support\Audit;
use App\Support\PermissionRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function __construct()
    {
        abort_unless(request()->user()?->hasPermission('*') ?? false, 403);
    }

    public function index(Request $request)
    {
        $users = User::query()
            ->with(['role', 'rbacGroups.role'])
            ->withCount(['rbacGroups', 'apiTokens'])
            ->when($request->filled('q'), function ($query) use ($request) {
                $search = trim((string) $request->query('q'));
                $query->where(fn ($q) => $q
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%"));
            })
            ->when($request->query('status') === 'active', fn ($query) => $query->where('active', true))
            ->when($request->query('status') === 'inactive', fn ($query) => $query->where('active', false))
            ->when($request->query('source') === 'local', fn ($query) => $query->whereNull('oidc_provider'))
            ->when($request->query('source') === 'oidc', fn ($query) => $query->whereNotNull('oidc_provider'))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('users.index', [
            'users' => $users,
            'roles' => Role::orderBy('label')->get(),
            'rbacGroups' => RbacGroup::where('is_active', true)->with('role')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:128'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'role_id' => ['required', 'exists:roles,id'],
            'rbac_group_ids' => ['nullable', 'array'],
            'rbac_group_ids.*' => ['integer', 'exists:rbac_groups,id'],
            'can_use_break_glass' => ['nullable', 'boolean'],
            'is_elevation_approver' => ['nullable', 'boolean'],
        ]);

        $user = DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'email' => Str::lower($data['email']),
                'password' => Str::random(64),
                'role_id' => $data['role_id'],
                'active' => true,
                'can_use_break_glass' => (bool) ($data['can_use_break_glass'] ?? false),
                'is_elevation_approver' => (bool) ($data['is_elevation_approver'] ?? false),
            ]);
            $user->rbacGroups()->sync($data['rbac_group_ids'] ?? []);

            Audit::record('user.created', $user, null, $this->accessSnapshot($user->fresh()));

            return $user;
        });

        if ($this->usesManualInvitationLinks()) {
            Audit::record('user.invitation_deferred', $user, null, [
                'reason' => 'mail_delivery_not_configured',
            ]);

            return redirect()->route('users.show', $user)->with(
                'warning',
                "User '{$user->name}' was created. Generate a one-time setup link and share it with them securely.",
            );
        }

        $status = Password::sendResetLink(['email' => $user->email]);
        Audit::record('user.invitation_requested', $user, null, ['status' => $status]);

        return redirect()->route('users.show', $user)->with(
            $status === Password::RESET_LINK_SENT ? 'success' : 'warning',
            $status === Password::RESET_LINK_SENT
                ? "User '{$user->name}' created and an invitation was sent."
                : "User '{$user->name}' was created, but the invitation could not be sent: ".__($status),
        );
    }

    public function show(User $user)
    {
        $user->load(['role', 'rbacGroups.role', 'apiTokens']);

        return view('users.show', [
            'managedUser' => $user,
            'roles' => Role::orderBy('label')->get(),
            'rbacGroups' => RbacGroup::with(['role', 'parent'])->orderBy('name')->get(),
            'resolution' => $user->permissionResolution(),
            'permissionRegistry' => PermissionRegistry::all(),
        ]);
    }

    public function update(Request $request, User $user)
    {
        $rules = [
            'role_id' => ['required', 'exists:roles,id'],
            'rbac_group_ids' => ['nullable', 'array'],
            'rbac_group_ids.*' => ['integer', 'exists:rbac_groups,id'],
            'can_use_break_glass' => ['nullable', 'boolean'],
            'is_elevation_approver' => ['nullable', 'boolean'],
        ];

        if (! $user->oidc_provider) {
            $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
            $rules += [
                'name' => ['required', 'string', 'max:128'],
                'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)],
            ];
        }

        $data = $request->validate($rules);
        $before = $this->accessSnapshot($user);

        DB::transaction(function () use ($data, $user, $before) {
            $identity = $user->oidc_provider ? [] : [
                'name' => $data['name'],
                'email' => Str::lower($data['email']),
            ];

            $user->update([
                ...$identity,
                'role_id' => $data['role_id'],
                'can_use_break_glass' => (bool) ($data['can_use_break_glass'] ?? false),
                'is_elevation_approver' => (bool) ($data['is_elevation_approver'] ?? false),
            ]);
            $user->rbacGroups()->sync($data['rbac_group_ids'] ?? []);
            AdministratorGuard::ensureActiveAdministratorRemains();

            $user->unsetRelation('rbacGroups')->unsetRelation('role');
            Audit::record('user.access_updated', $user, $before, $this->accessSnapshot($user->fresh()));
        });

        $updatedUser = $user->fresh();
        $destination = $updatedUser->is(request()->user()) && ! $updatedUser->hasPermission('*')
            ? route('dashboard')
            : route('users.show', $updatedUser);

        return redirect($destination)->with('success', "User '{$updatedUser->name}' updated.");
    }

    public function toggle(User $user)
    {
        if ($user->is(request()->user()) && $user->active) {
            throw ValidationException::withMessages([
                'active' => 'You cannot deactivate your own account.',
            ]);
        }

        $before = $this->accessSnapshot($user);
        $revoked = ['sessions' => 0, 'api_tokens' => 0];

        DB::transaction(function () use ($user, $before, &$revoked) {
            $user->update(['active' => ! $user->active]);

            if (! $user->active) {
                $elevations = PermissionElevation::query()
                    ->where('requester_user_id', $user->id)
                    ->whereIn('status', [PermissionElevation::STATUS_PENDING, PermissionElevation::STATUS_APPROVED])
                    ->lockForUpdate()
                    ->get();
                foreach ($elevations as $elevation) {
                    $elevation->update([
                        'status' => PermissionElevation::STATUS_REVOKED,
                        'revoked_at' => now(),
                        'decision_note' => 'Automatically revoked because the user was deactivated.',
                    ]);
                    Audit::record('elevation.revoked_user_deactivated', $elevation);
                }

                $revoked['api_tokens'] = $user->apiTokens()->delete();
                $revoked['sessions'] = DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)
                    ->delete();
                $user->forceFill(['remember_token' => Str::random(60)])->save();
            }

            AdministratorGuard::ensureActiveAdministratorRemains();
            Audit::record(
                $user->active ? 'user.activated' : 'user.deactivated',
                $user,
                $before,
                [...$this->accessSnapshot($user->fresh()), 'revoked' => $revoked],
            );
        });

        return back()->with('success', $user->active
            ? "User '{$user->name}' activated."
            : "User '{$user->name}' deactivated; sessions and API tokens were revoked.");
    }

    public function sendPasswordReset(User $user)
    {
        if ($user->oidc_provider) {
            throw ValidationException::withMessages([
                'password' => 'OIDC-managed users must reset credentials through their identity provider.',
            ]);
        }

        if (! $user->active) {
            throw ValidationException::withMessages([
                'password' => 'Activate this user before sending a password reset.',
            ]);
        }

        if ($this->usesManualInvitationLinks()) {
            throw ValidationException::withMessages([
                'password' => 'Email delivery is not configured. Generate a one-time setup link instead.',
            ]);
        }

        $status = Password::sendResetLink(['email' => $user->email]);
        Audit::record('user.password_reset_requested', $user, null, ['status' => $status]);

        return back()->with(
            $status === Password::RESET_LINK_SENT ? 'success' : 'warning',
            $status === Password::RESET_LINK_SENT ? __($status) : 'Reset link could not be sent: '.__($status),
        );
    }

    public function createInvitationLink(User $user)
    {
        abort_unless($this->usesManualInvitationLinks(), 409, 'Manual invitation links are disabled while email delivery is configured.');

        if ($user->oidc_provider) {
            throw ValidationException::withMessages([
                'password' => 'OIDC-managed users must reset credentials through their identity provider.',
            ]);
        }

        if (! $user->active) {
            throw ValidationException::withMessages([
                'password' => 'Activate this user before generating an invitation link.',
            ]);
        }

        $token = Password::createToken($user);
        $expiresInMinutes = (int) config('auth.passwords.users.expire', 60);

        Audit::record('user.invitation_link_created', $user, null, [
            'expires_in_minutes' => $expiresInMinutes,
        ]);

        return response()
            ->view('users.invitation-link', [
                'managedUser' => $user,
                'invitationUrl' => route('password.reset', [
                    'token' => $token,
                    'email' => $user->email,
                ]),
                'expiresInMinutes' => $expiresInMinutes,
            ])
            ->header('Cache-Control', 'no-store, private')
            ->header('Pragma', 'no-cache');
    }

    private function usesManualInvitationLinks(): bool
    {
        return config('mail.default') === 'log';
    }

    private function accessSnapshot(User $user): array
    {
        $user->loadMissing(['role', 'rbacGroups']);

        return [
            'name' => $user->name,
            'email' => $user->email,
            'active' => $user->active,
            'identity_source' => $user->oidc_provider ?: 'local',
            'role_id' => $user->role_id,
            'role' => $user->role?->name,
            'rbac_group_ids' => $user->rbacGroups->pluck('id')->sort()->values()->all(),
            'can_use_break_glass' => $user->can_use_break_glass,
            'is_elevation_approver' => $user->is_elevation_approver,
        ];
    }
}
