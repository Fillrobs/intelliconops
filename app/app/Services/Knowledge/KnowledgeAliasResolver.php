<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeConcept;
use App\Models\KnowledgeSourceRevision;
use Illuminate\Database\Eloquent\Builder;

class KnowledgeAliasResolver
{
    /**
     * @param  array<int>  $overlayGroupIds
     * @return array{terms: array<int, string>, matched_concepts: array<int, string>}
     */
    public function resolve(string $query, array $overlayGroupIds, ?string $provider, ?string $osFamily): array
    {
        $normalizedQuery = $this->normalize($query);
        $terms = $this->tokens($normalizedQuery);
        $matchedConcepts = [];

        $concepts = $this->eligibleConcepts($overlayGroupIds, $provider, $osFamily)
            ->with('aliases')
            ->orderBy('id')
            ->limit(500)
            ->get();

        foreach ($concepts as $concept) {
            $keyTail = str_contains($concept->key, ':') ? str($concept->key)->after(':')->toString() : $concept->key;
            $labels = collect([$concept->label, $keyTail])
                ->merge($concept->aliases->pluck('alias'))
                ->map(fn (mixed $label): string => $this->normalize((string) $label))
                ->filter(fn (string $label): bool => mb_strlen($label) >= 3)
                ->unique()
                ->values();
            if (! $labels->contains(fn (string $label): bool => $this->containsPhrase($normalizedQuery, $label))) {
                continue;
            }

            $matchedConcepts[] = $concept->key;
            foreach ($labels as $label) {
                array_push($terms, ...$this->tokens($label));
            }
        }

        return [
            'terms' => array_slice(array_values(array_unique($terms)), 0, 50),
            'matched_concepts' => array_slice(array_values(array_unique($matchedConcepts)), 0, 20),
        ];
    }

    /**
     * @param  array<int, string>  $keys
     * @param  array<int>  $overlayGroupIds
     * @return array<int, string>
     */
    public function eligibleConceptKeys(array $keys, array $overlayGroupIds, ?string $provider, ?string $osFamily): array
    {
        return $this->eligibleConcepts($overlayGroupIds, $provider, $osFamily)
            ->whereIn('key', $keys)
            ->pluck('key')
            ->all();
    }

    /**
     * @param  array<int>  $overlayGroupIds
     * @return Builder<KnowledgeConcept>
     */
    private function eligibleConcepts(array $overlayGroupIds, ?string $provider, ?string $osFamily): Builder
    {
        return KnowledgeConcept::query()
            ->where('state', KnowledgeConcept::APPROVED)
            ->where(function ($scope) use ($overlayGroupIds): void {
                $scope->whereNull('rbac_group_id');
                if ($overlayGroupIds !== []) {
                    $scope->orWhereIn('rbac_group_id', $overlayGroupIds);
                }
            })
            ->where(function ($provenance) use ($provider, $osFamily): void {
                $provenance->whereNull('source_revision_id')
                    ->orWhereHas('sourceRevision', fn ($revision) => $revision
                        ->where('state', KnowledgeSourceRevision::APPROVED)
                        ->where(fn ($validity) => $validity->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
                        ->where(fn ($validity) => $validity->whereNull('valid_until')->orWhere('valid_until', '>', now()))
                        ->when($provider, fn ($scope) => $scope->where(fn ($providerScope) => $providerScope->whereNull('provider')->orWhere('provider', $provider)))
                        ->when($osFamily, fn ($scope) => $scope->where(fn ($osScope) => $osScope->whereNull('os_family')->orWhere('os_family', $osFamily))));
            });
    }

    private function normalize(string $value): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}_-]+/u', ' ', mb_strtolower($value)));
    }

    /** @return array<int, string> */
    private function tokens(string $value): array
    {
        return collect(preg_split('/\s+/u', $value) ?: [])
            ->filter(fn (string $term): bool => mb_strlen($term) >= 3)
            ->take(30)
            ->values()
            ->all();
    }

    private function containsPhrase(string $query, string $phrase): bool
    {
        return str_contains(' '.$query.' ', ' '.$phrase.' ');
    }
}
