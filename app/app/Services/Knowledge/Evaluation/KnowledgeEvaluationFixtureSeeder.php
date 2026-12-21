<?php

namespace App\Services\Knowledge\Evaluation;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeSourceRevision;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class KnowledgeEvaluationFixtureSeeder
{
    /**
     * Seed only the repository's synthetic, sanitised evaluation catalogue.
     *
     * @param  array<int, array<string, mixed>>  $sourceCatalog
     * @return array{created: int, unchanged: int}
     */
    public function seed(array $sourceCatalog, User $actor): array
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Synthetic evaluation sources cannot be seeded in production.');
        }

        return DB::transaction(function () use ($sourceCatalog, $actor): array {
            $created = 0;
            $unchanged = 0;
            foreach ($sourceCatalog as $attributes) {
                $slug = $attributes['slug'] ?? null;
                $content = $attributes['content'] ?? null;
                if (! is_string($slug) || $slug === '' || ! is_string($content)) {
                    throw new RuntimeException('The frozen evaluation source catalogue is invalid.');
                }

                $approved = (bool) ($attributes['is_approved'] ?? true);
                $checksum = hash('sha256', $content);
                $existing = AutomationKnowledgeSource::withTrashed()->where('slug', $slug)->first();
                if ($existing) {
                    if (! $this->matchesFixture($existing, $attributes, $checksum, $approved)) {
                        throw new RuntimeException("Evaluation source [{$slug}] differs from the frozen fixture; it was not overwritten.");
                    }

                    $unchanged++;

                    continue;
                }

                AutomationKnowledgeSource::query()->create([
                    'title' => $attributes['title'],
                    'slug' => $slug,
                    'category' => $attributes['category'],
                    'source_type' => $attributes['source_type'] ?? 'security_policy',
                    'owner_user_id' => $actor->id,
                    'provider' => $attributes['provider'] ?? null,
                    'os_family' => $attributes['os_family'] ?? null,
                    'tags' => $attributes['tags'] ?? [],
                    'content' => $content,
                    'checksum' => $checksum,
                    'is_approved' => $approved,
                    'data_classification' => $approved ? 'public' : 'unknown',
                    'policy_authority' => 'advisory',
                    'created_by' => $actor->id,
                    'approved_by' => $approved ? $actor->id : null,
                    'approved_at' => $approved ? ($attributes['approved_at'] ?? now()) : null,
                ]);
                $created++;
            }

            return compact('created', 'unchanged');
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $sourceCatalog
     */
    public function verify(array $sourceCatalog): void
    {
        foreach ($sourceCatalog as $attributes) {
            $slug = $attributes['slug'] ?? null;
            $content = $attributes['content'] ?? null;
            if (! is_string($slug) || ! is_string($content)) {
                throw new RuntimeException('The frozen evaluation source catalogue is invalid.');
            }

            $approved = (bool) ($attributes['is_approved'] ?? true);
            $source = AutomationKnowledgeSource::withTrashed()->where('slug', $slug)->first();
            if (! $source || ! $this->matchesFixture($source, $attributes, hash('sha256', $content), $approved)) {
                throw new RuntimeException("Evaluation source [{$slug}] does not match the frozen fixture.");
            }
        }
    }

    /** @param array<string, mixed> $attributes */
    private function matchesFixture(
        AutomationKnowledgeSource $source,
        array $attributes,
        string $checksum,
        bool $approved,
    ): bool {
        $revisionState = $approved ? KnowledgeSourceRevision::APPROVED : KnowledgeSourceRevision::REVIEW_REQUIRED;

        return ! $source->trashed()
            && $source->checksum === $checksum
            && (bool) $source->is_approved === $approved
            && $source->source_type === ($attributes['source_type'] ?? 'security_policy')
            && $source->category === $attributes['category']
            && $source->provider === ($attributes['provider'] ?? null)
            && $source->os_family === ($attributes['os_family'] ?? null)
            && $source->data_classification === ($approved ? 'public' : 'unknown')
            && $source->policy_authority === 'advisory'
            && ($source->tags ?? []) === ($attributes['tags'] ?? [])
            && $source->currentRevision?->state === $revisionState;
    }
}
