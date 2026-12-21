<?php

namespace App\Services;

use App\Models\AutomationKnowledgeSource;
use App\Models\KnowledgeSourceRevision;
use App\Models\User;
use App\Services\Knowledge\KnowledgeScopeResolver;
use Illuminate\Support\Collection;

class AutomationKnowledgeRetriever
{
    public function __construct(private readonly KnowledgeScopeResolver $scopeResolver) {}

    public function retrieve(
        string $prompt,
        ?string $provider = null,
        ?string $osFamily = null,
        int $limit = 5,
        ?User $user = null,
        ?int $rbacGroupId = null,
        ?int $targetVmGroupId = null,
    ): Collection {
        if ($user && ! $user->hasPermission('knowledge.read')) {
            return collect();
        }

        $overlayGroupIds = $user
            ? $this->scopeResolver->overlayGroupIds($user, $rbacGroupId, $targetVmGroupId)
            : [];
        $terms = collect(preg_split('/[^a-z0-9]+/i', strtolower($prompt)) ?: [])
            ->filter(fn (string $term) => mb_strlen($term) >= 3)
            ->unique()
            ->take(30);

        return AutomationKnowledgeSource::query()
            ->with('currentRevision')
            ->where('is_approved', true)
            ->whereHas('currentRevision', function ($query) use ($overlayGroupIds): void {
                $query->where('state', KnowledgeSourceRevision::APPROVED)
                    ->where(fn ($validity) => $validity->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
                    ->where(fn ($validity) => $validity->whereNull('valid_until')->orWhere('valid_until', '>', now()))
                    ->where(function ($scope) use ($overlayGroupIds): void {
                        $scope->whereNull('rbac_group_id');
                        if ($overlayGroupIds !== []) {
                            $scope->orWhereIn('rbac_group_id', $overlayGroupIds);
                        }
                    });
            })
            ->when($provider, fn ($query) => $query->where(fn ($scope) => $scope->whereNull('provider')->orWhere('provider', $provider)))
            ->when($osFamily, fn ($query) => $query->where(fn ($scope) => $scope->whereNull('os_family')->orWhere('os_family', $osFamily)))
            ->latest('approved_at')
            ->limit(100)
            ->get()
            ->map(function (AutomationKnowledgeSource $source) use ($terms, $provider, $osFamily) {
                $title = strtolower($source->title);
                $tags = strtolower(implode(' ', $source->tags ?? []));
                $content = strtolower($source->content);
                $score = ($source->provider === $provider ? 8 : 0) + ($source->os_family === $osFamily ? 8 : 0);
                foreach ($terms as $term) {
                    $score += str_contains($title, $term) ? 6 : 0;
                    $score += str_contains($tags, $term) ? 4 : 0;
                    $score += min(3, substr_count($content, $term));
                }
                $source->setAttribute('retrieval_score', $score);

                return $source;
            })
            ->filter(fn (AutomationKnowledgeSource $source) => $source->retrieval_score > 0 || $terms->isEmpty())
            ->sortByDesc('retrieval_score')
            ->take($limit)
            ->values();
    }

    public function context(Collection $sources): array
    {
        $remaining = 12000;

        return $sources->map(function (AutomationKnowledgeSource $source) use (&$remaining) {
            $content = str($source->content)->limit(min(3000, $remaining), '')->toString();
            $remaining -= mb_strlen($content);

            return [
                'id' => $source->id,
                'source_revision_id' => $source->current_revision_id,
                'revision' => $source->currentRevision?->revision,
                'title' => $source->title,
                'category' => $source->category,
                'provider' => $source->provider,
                'os_family' => $source->os_family,
                'tags' => $source->tags ?? [],
                'content' => $content,
                'checksum' => $source->checksum,
            ];
        })->filter(fn (array $item) => $item['content'] !== '')->values()->all();
    }
}
