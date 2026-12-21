<?php

namespace App\Services\Knowledge;

use App\Models\KnowledgeChunk;
use App\Models\KnowledgeSourceRevision;
use Illuminate\Support\Facades\DB;
use LogicException;

class KnowledgeIngestionService
{
    public function __construct(private readonly KnowledgeChunker $chunker) {}

    /** @return array{revision_id: int, chunker_version: string, chunks: int, created: int, existing: int} */
    public function chunkRevision(KnowledgeSourceRevision $revision, bool $dryRun = false): array
    {
        $version = $this->chunker->version();
        $definitions = $this->chunker->chunk($revision);
        $summary = [
            'revision_id' => (int) $revision->id,
            'chunker_version' => $version,
            'chunks' => count($definitions),
            'created' => 0,
            'existing' => 0,
        ];

        return DB::transaction(function () use ($revision, $version, $definitions, $dryRun, $summary): array {
            foreach ($definitions as $definition) {
                $existing = KnowledgeChunk::query()
                    ->where('knowledge_source_revision_id', $revision->id)
                    ->where('chunker_version', $version)
                    ->where('ordinal', $definition['ordinal'])
                    ->first();

                if ($existing) {
                    if (! hash_equals($existing->checksum, $definition['checksum'])) {
                        throw new LogicException(
                            "Chunker {$version} produced different output for revision {$revision->id}, chunk {$definition['ordinal']}. Bump the chunker version.",
                        );
                    }
                    $summary['existing']++;

                    continue;
                }

                $summary['created']++;
                if ($dryRun) {
                    continue;
                }

                KnowledgeChunk::query()->create([
                    'knowledge_source_revision_id' => $revision->id,
                    'rbac_group_id' => $revision->rbac_group_id,
                    'chunker_version' => $version,
                    ...$definition,
                    'search_text' => $this->searchText($revision, $definition['heading_path'], $definition['content']),
                ]);
            }

            return $summary;
        });
    }

    /** @param array<int, string> $headingPath */
    private function searchText(KnowledgeSourceRevision $revision, array $headingPath, string $content): string
    {
        $revisionTags = $revision->getAttribute('tags');
        $tags = is_array($revisionTags)
            ? implode(' ', array_filter($revisionTags, 'is_string'))
            : (is_string($revisionTags) ? $revisionTags : '');

        return implode("\n", array_filter([
            $revision->title,
            implode(' / ', $headingPath),
            $tags,
            $content,
        ], fn (string $value): bool => $value !== ''));
    }
}
