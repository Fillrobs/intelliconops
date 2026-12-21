<?php

namespace App\Console\Commands;

use App\Services\Knowledge\KnowledgeOntologyLinter;
use Illuminate\Console\Command;

class LintKnowledgeOntology extends Command
{
    protected $signature = 'automation-knowledge:lint-ontology
                            {--json : Emit machine-readable JSON}
                            {--strict : Treat warnings as failures}';

    protected $description = 'Validate ontology records and lint the approved knowledge graph without changing data';

    public function handle(KnowledgeOntologyLinter $linter): int
    {
        $report = $linter->lint();

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            return $this->exitCode($report);
        }

        $this->info("Automation Knowledge ontology {$report['ontology_version']} integrity report");
        $this->table(['Record', 'Inspected'], [
            ['Concepts', $report['inspected']['concepts']],
            ['Assertions', $report['inspected']['assertions']],
            ['Edges', $report['inspected']['edges']],
            ['Errors', $report['counts']['errors']],
            ['Warnings', $report['counts']['warnings']],
        ]);

        if ($report['issues'] !== []) {
            $this->table(['Severity', 'Code', 'Record', 'Message'], array_map(
                fn (array $issue): array => [
                    strtoupper($issue['severity']),
                    $issue['code'],
                    $issue['record_type'].($issue['record_id'] === null ? '' : ":{$issue['record_id']}"),
                    $issue['message'],
                ],
                $report['issues'],
            ));
        }

        $exitCode = $this->exitCode($report);
        if ($exitCode === self::SUCCESS) {
            $this->info($report['counts']['warnings'] > 0
                ? 'Ontology integrity checks passed with review warnings.'
                : 'Ontology integrity checks passed.');
        } else {
            $this->error('Ontology integrity checks failed. Review the reported records; this command made no changes.');
        }

        return $exitCode;
    }

    /** @param array{counts: array{errors: int, warnings: int}} $report */
    private function exitCode(array $report): int
    {
        return $report['counts']['errors'] > 0 || ($this->option('strict') && $report['counts']['warnings'] > 0)
            ? self::FAILURE
            : self::SUCCESS;
    }
}
