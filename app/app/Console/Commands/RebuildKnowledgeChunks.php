<?php

namespace App\Console\Commands;

use App\Models\KnowledgeSourceRevision;
use App\Services\Knowledge\KnowledgeIngestionService;
use Illuminate\Console\Command;

class RebuildKnowledgeChunks extends Command
{
    protected $signature = 'automation-knowledge:rebuild-chunks
                            {--revision= : Process one source revision ID}
                            {--after=0 : Resume after this source revision ID}
                            {--limit=0 : Maximum revisions to process; zero means all}
                            {--approved-only : Process only approved revisions}
                            {--dry-run : Compute the projection without writing chunks}
                            {--json : Emit machine-readable JSON}';

    protected $description = 'Build deterministic, versioned chunks for Automation Knowledge source revisions';

    public function handle(KnowledgeIngestionService $ingestion): int
    {
        $revisionOption = $this->option('revision');
        $afterOption = $this->option('after');
        $limitOption = $this->option('limit');
        if (($revisionOption !== null && ! is_string($revisionOption) && ! is_int($revisionOption))
            || (! is_string($afterOption) && ! is_int($afterOption))
            || (! is_string($limitOption) && ! is_int($limitOption))) {
            $this->error('Revision, after, and limit options must be numeric values.');

            return self::INVALID;
        }

        $revisionId = is_int($revisionOption) ? (string) $revisionOption : $revisionOption;
        $after = (int) $afterOption;
        $limit = (int) $limitOption;
        if ($after < 0 || $limit < 0 || ($revisionId !== null && (! ctype_digit($revisionId) || (int) $revisionId < 1))) {
            $this->error('Revision, after, and limit values must be non-negative integers; revision must be at least one.');

            return self::INVALID;
        }

        $query = KnowledgeSourceRevision::query()
            ->when($revisionId !== null, fn ($query) => $query->whereKey((int) $revisionId))
            ->when($revisionId === null && $after > 0, fn ($query) => $query->where('id', '>', $after))
            ->when($this->option('approved-only'), fn ($query) => $query->where('state', KnowledgeSourceRevision::APPROVED))
            ->orderBy('id');
        if ($limit > 0) {
            $query->limit($limit);
        }

        $summary = [
            'dry_run' => (bool) $this->option('dry-run'),
            'revisions' => 0,
            'chunks' => 0,
            'created' => 0,
            'existing' => 0,
            'last_revision_id' => null,
        ];

        foreach ($query->cursor() as $revision) {
            $result = $ingestion->chunkRevision($revision, $summary['dry_run']);
            $summary['revisions']++;
            $summary['chunks'] += $result['chunks'];
            $summary['created'] += $result['created'];
            $summary['existing'] += $result['existing'];
            $summary['last_revision_id'] = $revision->id;
        }

        if ($revisionId !== null && $summary['revisions'] === 0) {
            $this->error("Knowledge source revision {$revisionId} was not found or is not eligible.");

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info($summary['dry_run'] ? 'Automation Knowledge chunk dry run' : 'Automation Knowledge chunks rebuilt');
        $this->table(['Measure', 'Value'], [
            ['Revisions', $summary['revisions']],
            ['Chunks', $summary['chunks']],
            ['Created', $summary['created']],
            ['Already present', $summary['existing']],
            ['Last revision ID', $summary['last_revision_id'] ?? 'none'],
        ]);

        return self::SUCCESS;
    }
}
