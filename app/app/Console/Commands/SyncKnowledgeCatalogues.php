<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Services\Knowledge\KnowledgeCatalogueProjector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;

class SyncKnowledgeCatalogues extends Command
{
    protected $signature = 'automation-knowledge:sync-catalogues
                            {--user= : Email of the acting ontology manager; defaults to the first administrator}
                            {--dry-run : Report the changes the sync would make without writing anything}
                            {--refuse-removals : Fail without writing if the sync would deprecate concepts or withdraw assertions}';

    protected $description = 'Deterministically project approved IaC modules, published Blueprints, and the enforced automation contracts into the knowledge ontology';

    public function handle(KnowledgeCatalogueProjector $projector): int
    {
        $user = $this->resolveUser();
        if (! $user) {
            $this->error('No acting user found. Pass --user=<email> for a user with the knowledge.ontology.manage permission.');

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');

        try {
            if ($this->option('refuse-removals')) {
                $preview = $projector->sync($user, true);
                if ($preview['concepts_deprecated'] > 0 || $preview['assertions_withdrawn'] > 0) {
                    $this->error("Refused: the sync would deprecate {$preview['concepts_deprecated']} concept(s) and withdraw {$preview['assertions_withdrawn']} assertion(s). Nothing was written.");

                    return self::FAILURE;
                }
            }
            $summary = $projector->sync($user, $dryRun);
        } catch (AuthorizationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['Action', $dryRun ? 'Would apply' : 'Applied'], [
            ['Concepts created', $summary['concepts_created']],
            ['Concepts approved (existing proposals)', $summary['concepts_approved']],
            ['Concepts deprecated (left catalogue)', $summary['concepts_deprecated']],
            ['Assertions created', $summary['assertions_created']],
            ['Assertions approved (existing proposals)', $summary['assertions_approved']],
            ['Assertions withdrawn (left catalogue)', $summary['assertions_withdrawn']],
            ['Skipped (already current)', $summary['skipped']],
        ]);

        foreach ($summary['errors'] as $error) {
            $this->warn($error);
        }

        if ($summary['errors'] !== []) {
            $this->error(count($summary['errors']).' record(s) need manual review.');

            return self::FAILURE;
        }

        $this->info($dryRun ? 'Dry run complete; nothing was written.' : 'Catalogue projection is in sync.');

        return self::SUCCESS;
    }

    private function resolveUser(): ?User
    {
        $email = $this->option('user');
        if ($email) {
            return User::query()->where('email', $email)->first();
        }

        $administratorRoleId = Role::query()->where('name', 'administrator')->value('id');

        return $administratorRoleId
            ? User::query()->where('role_id', $administratorRoleId)->orderBy('id')->first()
            : null;
    }
}
