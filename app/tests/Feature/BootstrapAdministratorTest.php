<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BootstrapAdministratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstraps_one_installation_specific_administrator(): void
    {
        $password = 'A-unique-local-password-2026!';

        $this->artisan('intelliconops:bootstrap-admin', [
            '--email' => 'Owner@Example.test',
            '--name' => 'Installation Owner',
        ])
            ->expectsQuestion('Administrator password', $password)
            ->expectsQuestion('Confirm administrator password', $password)
            ->expectsOutput('Administrator owner@example.test created.')
            ->assertSuccessful();

        $administrator = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $this->assertTrue(Hash::check($password, $administrator->password));
        $this->assertTrue($administrator->active);
        $this->assertTrue($administrator->is_elevation_approver);
        $this->assertTrue($administrator->role->isAdministrator());
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $administrator->id,
            'action' => 'user.initial_administrator_bootstrapped',
            'auditable_id' => $administrator->id,
        ]);
    }

    public function test_refuses_bootstrap_when_an_administrator_already_exists(): void
    {
        $administratorRole = Role::query()->where('name', 'administrator')->firstOrFail();
        User::factory()->create(['role_id' => $administratorRole->id]);

        $before = User::query()->count();

        $exit = Artisan::call('intelliconops:bootstrap-admin', [
            '--email' => 'replacement@example.test',
            '--name' => 'Replacement',
        ]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('already exists', Artisan::output());
        $this->assertSame($before, User::query()->count());
    }

    public function test_refuses_duplicate_email_and_reveals_no_password(): void
    {
        User::factory()->create(['email' => 'existing@example.test']);
        $password = 'A-unique-local-password-2026!';

        $this->artisan('intelliconops:bootstrap-admin', [
            '--email' => 'existing@example.test',
            '--name' => 'Installation Owner',
        ])
            ->expectsQuestion('Administrator password', $password)
            ->expectsQuestion('Confirm administrator password', $password)
            ->expectsOutputToContain('email has already been taken')
            ->assertFailed();

        $this->assertStringNotContainsString($password, Artisan::output());
        $this->assertFalse(User::query()
            ->whereRelation('role', 'name', 'administrator')
            ->exists());
    }
}
