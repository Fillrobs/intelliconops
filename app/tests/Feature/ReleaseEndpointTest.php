<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReleaseEndpointTest extends TestCase
{
    public function test_release_endpoint_reports_release_sha(): void
    {
        $this->app['config']->set('app.release_sha', 'deadbeefcafef00d');

        $response = $this->getJson('/release');

        $response->assertOk()
            ->assertJson([
                'status' => 'up',
                'release_sha' => 'deadbeefcafef00d',
            ]);
    }

    public function test_release_endpoint_defaults_to_dev_without_config(): void
    {
        $response = $this->getJson('/release');

        $response->assertOk()
            ->assertJsonStructure(['status', 'environment', 'release_sha']);
    }

    public function test_layout_footer_displays_the_short_release_sha_and_environment(): void
    {
        $this->app['config']->set('app.release_sha', 'deadbeefcafef00d');
        $this->app['config']->set('app.env', 'staging');

        $this->view('layouts.app', ['errors' => new ViewErrorBag])
            ->assertSee('release deadbeef &middot; staging', false);
    }

    #[DataProvider('sidebarEnvironmentProvider')]
    public function test_layout_uses_request_hostname_for_environment_appearance(string $url, string $environment, string $favicon): void
    {
        $this->app->instance('request', Request::create($url));

        $this->view('layouts.app', ['errors' => new ViewErrorBag])
            ->assertSee("app-sidebar app-sidebar--{$environment}", false)
            ->assertSee("data-deployment-environment=\"{$environment}\"", false)
            ->assertSee($favicon.'?v=20260814-environment-v2', false);

        $this->view('api-docs')
            ->assertSee($favicon.'?v=20260814-environment-v2', false);
    }

    public static function sidebarEnvironmentProvider(): array
    {
        return [
            'development hostname' => ['https://intelliconops.test/', 'development', 'favicon-development.svg'],
            'localhost development' => ['http://localhost/', 'development', 'favicon-development.svg'],
            'staging hostname' => ['https://staging.intelliconops.test/', 'staging', 'favicon-staging.svg'],
            'production hostname' => ['https://app.intelliconops.com/', 'production', 'favicon.svg'],
        ];
    }
}
