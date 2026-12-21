<?php

namespace Tests\Feature;

use Tests\TestCase;

class LoginPageTest extends TestCase
{
    public function test_login_page_has_an_accessible_password_visibility_control(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('id="login_password"', false)
            ->assertSee('autocomplete="current-password"', false)
            ->assertSee('id="toggle_login_password"', false)
            ->assertSee('aria-label="Show password"', false)
            ->assertSee('aria-controls="login_password"', false)
            ->assertSee('aria-pressed="false"', false);
    }
}
