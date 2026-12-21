<?php

namespace App\Console\Commands;

use App\Models\Blueprint;
use Illuminate\Console\Command;

class BlueprintLifecycle extends Command
{
    protected $signature = 'intelliconops:blueprint
                            {action : publish, deprecate, retire, or list}
                            {--name= : Blueprint name (required for publish/deprecate/retire)}
                            {--changelog= : Change log message for publishing}
                            {--user= : User ID for attribution (default: 1)}';

    protected $description = 'Manage blueprint lifecycle: publish, deprecate, retire, list versions';

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'publish' => $this->publish(),
            'deprecate' => $this->deprecate(),
            'retire' => $this->retire(),
            'list' => $this->listBlueprints(),
            default => $this->unknownAction(),
        };
    }

    private function publish(): int
    {
        $blueprint = $this->findBlueprint();
        if (! $blueprint) {
            return self::FAILURE;
        }

        if (! in_array($blueprint->status, ['draft', 'deprecated'], true)) {
            $this->error("Blueprint '{$blueprint->name}' is '{$blueprint->status}'. Can only publish from 'draft' or 'deprecated'.");

            return self::FAILURE;
        }

        $isRepublish = $blueprint->status === 'deprecated';
        $userId = (int) ($this->option('user') ?: 1);
        $changelog = $this->option('changelog');

        $version = $blueprint->publishVersion($changelog ?: ($isRepublish ? 'Re-published from deprecated.' : null), $userId);

        $this->info("✓ Blueprint '{$blueprint->label}' v{$version->version} ".($isRepublish ? 're-' : '').'published.');
        if ($changelog) {
            $this->line("  Changelog: {$changelog}");
        }

        return self::SUCCESS;
    }

    private function deprecate(): int
    {
        $blueprint = $this->findBlueprint();
        if (! $blueprint) {
            return self::FAILURE;
        }

        if (! in_array($blueprint->status, ['published', 'retired'], true)) {
            $this->error("Blueprint '{$blueprint->name}' is '{$blueprint->status}'. Can only deprecate from 'published' or 'retired'.");

            return self::FAILURE;
        }

        $blueprint->transitionTo('deprecated');
        $this->info("✓ Blueprint '{$blueprint->label}' ".($blueprint->wasChanged('status') ? 'deprecated.' : 'restored to deprecated.'));

        return self::SUCCESS;
    }

    private function retire(): int
    {
        $blueprint = $this->findBlueprint();
        if (! $blueprint) {
            return self::FAILURE;
        }

        if ($blueprint->status !== 'deprecated') {
            $this->error("Blueprint '{$blueprint->name}' is '{$blueprint->status}'. Only deprecated blueprints can be retired.");

            return self::FAILURE;
        }

        $blueprint->transitionTo('retired');
        $this->info("✓ Blueprint '{$blueprint->label}' retired.");

        return self::SUCCESS;
    }

    private function listBlueprints(): int
    {
        $blueprints = Blueprint::with('versions')->orderBy('category')->orderBy('sort_order')->get();

        if ($blueprints->isEmpty()) {
            $this->info('No blueprints found.');

            return self::SUCCESS;
        }

        foreach ($blueprints as $bp) {
            $badge = match ($bp->status) {
                'published' => '<fg=green>PUB</>',
                'draft' => '<fg=gray>DRFT</>',
                'deprecated' => '<fg=yellow>DEPR</>',
                'retired' => '<fg=red>RET</>',
                default => $bp->status,
            };

            $this->line("  {$badge} {$bp->label}  v{$bp->version}  ({$bp->versions->count()} snapshots)");
        }

        return self::SUCCESS;
    }

    private function findBlueprint(): ?Blueprint
    {
        $name = $this->option('name');
        if (! $name) {
            $this->error('The --name option is required.');

            return null;
        }

        $blueprint = Blueprint::where('name', $name)->first();
        if (! $blueprint) {
            $this->error("Blueprint '{$name}' not found.");
        }

        return $blueprint;
    }

    private function unknownAction(): int
    {
        $this->error("Unknown action '{$this->argument('action')}'. Valid: publish, deprecate, retire, list.");

        return self::FAILURE;
    }
}
