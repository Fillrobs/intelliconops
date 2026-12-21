<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property array<int, string> $modes
 * @property array<string, mixed> $configuration_snapshot
 * @property array<string, mixed> $report
 */
class KnowledgeEvaluationRun extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'modes' => 'array',
            'configuration_snapshot' => 'array',
            'report' => 'array',
        ];
    }
}
