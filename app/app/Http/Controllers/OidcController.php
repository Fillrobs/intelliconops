<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Support\AdministratorGuard;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;

class OidcController extends Controller
{
    /**
     * Redirect the user to the OIDC provider's consent page.
     */
    public function redirect()
    {
        abort_unless(config('services.oidc.enabled'), 404);

        return Socialite::driver('oidc')->redirect();
    }

    /**
     * Handle the OIDC callback, provision the user, and log them in.
     */
    public function callback(Request $request)
    {
        abort_unless(config('services.oidc.enabled'), 404);

        try {
            $oidcUser = Socialite::driver('oidc')->user();
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('login')
                ->withErrors(['oidc' => 'SSO authentication failed. Please try again or use local credentials.']);
        }

        $provider = 'oidc';
        $oidcId = $oidcUser->getId();

        if (blank($oidcId)) {
            return redirect()->route('login')
                ->withErrors(['oidc' => 'The SSO provider did not return a valid user identifier.']);
        }

        // Find existing user by OIDC ID or email
        $user = User::where('oidc_provider', $provider)
            ->where('oidc_id', $oidcId)
            ->first();

        if (! $user && $oidcUser->getEmail()) {
            // Try email match for existing local accounts linking to OIDC
            $user = User::where('email', $oidcUser->getEmail())
                ->whereNull('oidc_id')
                ->first();
        }

        if (! $user) {
            // Auto-provision: create a new user from OIDC claims
            $user = $this->provisionUser($oidcUser, $provider, $oidcId);
        } else {
            // Update existing user with latest OIDC data
            try {
                $this->updateFromOidc($user, $oidcUser, $provider, $oidcId);
            } catch (ValidationException) {
                return redirect()->route('login')->withErrors([
                    'oidc' => 'SSO role synchronisation was blocked because it would remove the final active administrator.',
                ]);
            }
        }

        abort_unless($user->active, 403, 'Your account has been deactivated. Contact a platform administrator.');

        Auth::login($user, remember: true);
        $request->session()->regenerate();
        $user->forceFill([
            'oidc_last_login_at' => now(),
            'last_login_at' => now(),
        ])->save();

        return redirect()->intended(route('dashboard'));
    }

    private function provisionUser($oidcUser, string $provider, string $oidcId): User
    {
        $email = $oidcUser->getEmail() ?: "{$oidcId}@oidc.internal";
        $name = $oidcUser->getName() ?: explode('@', $email)[0];

        // Resolve role from group claims
        $groups = $this->extractGroups($oidcUser);
        $role = $this->mapGroupsToRole($groups);

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt(Str::random(64)),
            'role_id' => $role?->id,
            'active' => true,
            'can_use_break_glass' => $role?->isAdministrator() ?? false,
            'oidc_id' => $oidcId,
            'oidc_provider' => $provider,
            'oidc_groups' => $groups,
        ]);

        Audit::record('user.oidc_provisioned', $user, null, $this->auditSnapshot($user));

        return $user;
    }

    private function updateFromOidc(User $user, $oidcUser, string $provider, string $oidcId): void
    {
        $groups = $this->extractGroups($oidcUser);

        $mappedRole = $this->mapGroupsToRole($groups);
        $before = $this->auditSnapshot($user);

        DB::transaction(function () use ($user, $oidcUser, $provider, $oidcId, $groups, $mappedRole, $before) {
            $user->update([
                'oidc_id' => $oidcId,
                'oidc_provider' => $provider,
                'oidc_groups' => $groups,
                'name' => $oidcUser->getName() ?: $user->name,
                ...($mappedRole ? ['role_id' => $mappedRole->id] : []),
            ]);

            AdministratorGuard::ensureActiveAdministratorRemains();
            Audit::record('user.oidc_synchronised', $user, $before, $this->auditSnapshot($user->fresh()));
        });
    }

    /**
     * Extract group names from the OIDC user's claims.
     */
    private function extractGroups($oidcUser): array
    {
        $claim = config('services.oidc.group_claim', 'groups');
        $raw = $oidcUser->user[$claim] ?? $oidcUser->user['groups'] ?? [];

        if (is_string($raw)) {
            $raw = json_decode($raw, true) ?: [$raw];
        }

        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, 'is_string'));
    }

    /**
     * Map OIDC group names to IntelliconOps roles.
     *
     * Returns the highest-privilege matched role, or null if no mapping exists.
     */
    private function mapGroupsToRole(array $groups): ?Role
    {
        $map = config('services.oidc.group_map', []);

        if (empty($map)) {
            return null;
        }

        // Resolve priorities from the roles table
        $roles = Role::whereIn('name', array_values($map))->pluck('id', 'name');
        $rolePriority = [
            'administrator' => 4,
            'vm_owner' => 3,
            'vm_group_member' => 2,
            'vm_viewer' => 1,
        ];

        $bestRole = null;
        $bestPriority = 0;

        foreach ($groups as $group) {
            $mapped = $map[$group] ?? null;
            if ($mapped && isset($roles[$mapped])) {
                $priority = $rolePriority[$mapped] ?? 0;
                if ($priority > $bestPriority) {
                    $bestRole = Role::find($roles[$mapped]);
                    $bestPriority = $priority;
                }
            }
        }

        return $bestRole;
    }

    private function auditSnapshot(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'active' => $user->active,
            'role_id' => $user->role_id,
            'oidc_provider' => $user->oidc_provider,
            'oidc_id' => $user->oidc_id,
            'oidc_groups' => $user->oidc_groups ?? [],
        ];
    }
}
