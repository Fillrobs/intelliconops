<?php

namespace App\Console\Commands;

use App\Services\AiDay2ArtifactService;
use Illuminate\Console\Command;

class PruneAiDay2Artifacts extends Command
{
    protected $signature = 'intelliconops:prune-ai-day2-artifacts';

    protected $description = 'Delete expired private AI Day-2 operation artifacts';

    public function handle(AiDay2ArtifactService $artifacts): int
    {
        $count = $artifacts->pruneExpired();
        $this->info("Pruned {$count} expired AI Day-2 artifact(s).");

        return self::SUCCESS;
    }
}
