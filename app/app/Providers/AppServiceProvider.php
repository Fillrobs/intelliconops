<?php

namespace App\Providers;

use App\Models\OrphanedResource;
use App\Services\Knowledge\Embedding\DeterministicEmbeddingProvider;
use App\Services\Knowledge\Embedding\EmbeddingEligibilityService;
use App\Services\Knowledge\Embedding\EmbeddingGenerationRegistry;
use App\Services\Knowledge\Embedding\EmbeddingInputPreprocessor;
use App\Services\Knowledge\Embedding\EmbeddingProviderException;
use App\Services\Knowledge\Embedding\EmbeddingProviderInterface;
use App\Services\Knowledge\Embedding\OllamaEmbeddingProvider;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use App\Services\Knowledge\Embedding\Storage\InMemoryEmbeddingStorage;
use App\Services\Knowledge\Embedding\Storage\PostgresEmbeddingStorage;
use App\Services\Knowledge\Embedding\Storage\UnavailableEmbeddingStorage;
use App\Socialite\OidcProvider;
use App\Support\TraceContext;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Facades\Socialite;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TraceContext::class);
        $this->app->singleton(EmbeddingGenerationRegistry::class);
        $this->app->singleton(EmbeddingEligibilityService::class);
        $this->app->singleton(EmbeddingInputPreprocessor::class);
        $this->app->singleton(InMemoryEmbeddingStorage::class);
        $this->app->singleton(PostgresEmbeddingStorage::class);
        $this->app->singleton(UnavailableEmbeddingStorage::class);

        $this->app->bind(EmbeddingProviderInterface::class, function ($app) {
            $registry = $app->make(EmbeddingGenerationRegistry::class);
            $driver = $registry->driver();

            return match ($driver) {
                'deterministic' => (string) config('app.env') === 'production'
                    ? throw new EmbeddingProviderException('The deterministic embedding provider cannot be selected in production.')
                    : $app->make(DeterministicEmbeddingProvider::class),
                'ollama' => $app->make(OllamaEmbeddingProvider::class),
                default => throw new EmbeddingProviderException("Unknown embedding driver [{$driver}]."),
            };
        });
        $this->app->bind(EmbeddingStorageInterface::class, function ($app) {
            $connection = (string) config('database.default');

            return match (true) {
                $connection === 'pgsql' => $app->make(PostgresEmbeddingStorage::class),
                (string) config('app.env') === 'testing' => $app->make(InMemoryEmbeddingStorage::class),
                default => $app->make(UnavailableEmbeddingStorage::class),
            };
        });
    }

    public function boot(): void
    {
        View::composer('layouts.app', function ($view) {
            if (auth()->check() && auth()->user()?->hasPermission('orphans.view')) {
                $view->with('orphanCount', OrphanedResource::uncleaned()->count());
            }
        });

        Socialite::extend('oidc', function () {
            $config = config('services.oidc');

            return Socialite::buildProvider(
                OidcProvider::class,
                [
                    'client_id' => $config['client_id'],
                    'client_secret' => $config['client_secret'],
                    'redirect' => $config['redirect'],
                    'base_url' => $config['base_url'],
                    'scopes' => $config['scopes'],
                ]
            );
        });
    }
}
