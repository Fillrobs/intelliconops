<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class BootstrapAdministrator extends Command
{
    protected $signature = 'intelliconops:bootstrap-admin
                            {--email= : Email address for the initial administrator}
                            {--name= : Display name for the initial administrator}';

    protected $description = 'Create the first installation-specific administrator';

    public function handle(): int
    {
        if (User::query()->whereRelation('role', 'name', 'administrator')->exists()) {
            $this->error('An administrator already exists. Bootstrap is allowed only once.');

            return self::FAILURE;
        }

        $email = Str::lower(trim((string) ($this->option('email') ?: $this->ask('Administrator email'))));
        $name = trim((string) ($this->option('name') ?: $this->ask('Administrator name')));
        $environmentPassword = env('INTELLICONOPS_ADMIN_BOOTSTRAP_PASSWORD');
        $password = is_string($environmentPassword) && $environmentPassword !== ''
            ? $environmentPassword
            : (string) $this->secret('Administrator password');
        $confirmation = is_string($environmentPassword) && $environmentPassword !== ''
            ? $environmentPassword
            : (string) $this->secret('Confirm administrator password');

        $validator = Validator::make(
            [
                'email' => $email,
                'name' => $name,
                'password' => $password,
                'password_confirmation' => $confirmation,
            ],
            [
                'email' => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
                'name' => ['required', 'string', 'min:2', 'max:255'],
                'password' => ['required', 'confirmed', Password::min(14)],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $administrator = DB::transaction(function () use ($email, $name, $password) {
            $role = Role::query()
                ->where('name', 'administrator')
                ->lockForUpdate()
                ->firstOrFail();

            if (User::query()->where('role_id', $role->getKey())->exists()) {
                throw new \RuntimeException('An administrator was created before this bootstrap completed.');
            }

            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'role_id' => $role->getKey(),
                'active' => true,
                'is_elevation_approver' => true,
                'email_verified_at' => now(),
            ]);

            Audit::record('user.initial_administrator_bootstrapped', $user, null, [
                'email' => $user->email,
                'name' => $user->name,
                'role' => 'administrator',
            ], $user->getKey());

            return $user;
        });

        $this->info("Administrator {$administrator->email} created.");
        $this->warn('Bootstrap cannot create another administrator. Use the administration UI for additional users.');

        return self::SUCCESS;
    }
}
