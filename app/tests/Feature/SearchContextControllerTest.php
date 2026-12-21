<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use App\Services\Knowledge\Embedding\Storage\InMemoryEmbeddingStorage;
use App\Services\Knowledge\LocalSearchContextMode;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchContextControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['env'] = 'local';
        config([
            'app.env' => 'local',
            'knowledge-retrieval.query_service_enabled' => true,
            'knowledge-embedding.enabled' => true,
            'knowledge-embedding.rollout_scopes' => 'global',
        ]);
        $this->app->instance(EmbeddingStorageInterface::class, new class extends InMemoryEmbeddingStorage
        {
            public function available(): bool
            {
                return true;
            }
        });
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    public function test_administrator_can_switch_and_reset_the_local_session_mode(): void
    {
        $administrator = $this->administrator();

        $this->actingAs($administrator)
            ->get(route('search-context.index'))
            ->assertOk()
            ->assertSee('Search Context')
            ->assertSee('Local-only control');

        $this->post(route('search-context.update'), ['mode' => 'lexical'])
            ->assertRedirect(route('search-context.index'))
            ->assertSessionHas(LocalSearchContextMode::SESSION_KEY, 'lexical');

        $this->get(route('search-context.index'))
            ->assertOk()
            ->assertSee('Lexical (session override)');

        $this->post(route('search-context.update'), ['mode' => 'configured'])
            ->assertRedirect(route('search-context.index'))
            ->assertSessionMissing(LocalSearchContextMode::SESSION_KEY);
    }

    public function test_hybrid_selection_is_rejected_when_embedding_is_disabled(): void
    {
        config(['knowledge-embedding.enabled' => false]);

        $this->actingAs($this->administrator())
            ->post(route('search-context.update'), ['mode' => 'hybrid'])
            ->assertSessionHasErrors('mode')
            ->assertSessionMissing(LocalSearchContextMode::SESSION_KEY);
    }

    public function test_search_context_is_hidden_from_non_local_environments_and_non_administrators(): void
    {
        $administrator = $this->administrator();
        $this->app['env'] = 'testing';
        config(['app.env' => 'testing']);

        $this->actingAs($administrator)
            ->get(route('search-context.index'))
            ->assertNotFound();

        $this->app['env'] = 'local';
        config(['app.env' => 'local']);

        $this->actingAs(User::factory()->create())
            ->get(route('search-context.index'))
            ->assertForbidden();
    }

    private function administrator(): User
    {
        return User::factory()->create([
            'role_id' => Role::query()->where('name', 'administrator')->firstOrFail()->id,
        ]);
    }
}
