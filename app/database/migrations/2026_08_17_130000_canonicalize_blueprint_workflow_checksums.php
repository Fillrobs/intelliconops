<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $canonicalize = function (mixed $value) use (&$canonicalize): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (array_is_list($value)) {
                return array_map(fn (mixed $item) => $canonicalize($item), $value);
            }

            ksort($value, SORT_STRING);

            return array_map(fn (mixed $item) => $canonicalize($item), $value);
        };
        $decode = static function (mixed $value): ?array {
            if (is_array($value)) {
                return $value;
            }
            if (! is_string($value) || $value === '') {
                return null;
            }

            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : null;
        };
        $checksum = static fn (array $definition): string => hash('sha256', json_encode(
            $canonicalize($definition),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
        $repairActions = static function (?array $actions) use ($checksum): ?array {
            if ($actions === null) {
                return null;
            }

            foreach ($actions as &$action) {
                if (is_array($action) && is_array($action['workflow_definition'] ?? null)) {
                    $action['workflow_checksum'] = $checksum($action['workflow_definition']);
                }
            }
            unset($action);

            return $actions;
        };

        DB::table('blueprint_versions')
            ->select(['id', 'workflow_definition', 'maintenance_actions'])
            ->orderBy('id')
            ->chunkById(100, function ($versions) use ($checksum, $decode, $repairActions): void {
                foreach ($versions as $version) {
                    $workflow = $decode($version->workflow_definition);
                    $actions = $repairActions($decode($version->maintenance_actions));
                    $updates = [];

                    if ($workflow !== null) {
                        $updates['workflow_checksum'] = $checksum($workflow);
                    }
                    if ($actions !== null) {
                        $updates['maintenance_actions'] = json_encode(
                            $actions,
                            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                        );
                    }
                    if ($updates !== []) {
                        DB::table('blueprint_versions')->where('id', $version->id)->update($updates);
                    }
                }
            });

        DB::table('blueprints')
            ->select(['id', 'maintenance_actions'])
            ->orderBy('id')
            ->chunkById(100, function ($blueprints) use ($decode, $repairActions): void {
                foreach ($blueprints as $blueprint) {
                    $actions = $repairActions($decode($blueprint->maintenance_actions));
                    if ($actions !== null) {
                        DB::table('blueprints')->where('id', $blueprint->id)->update([
                            'maintenance_actions' => json_encode(
                                $actions,
                                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                            ),
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Original order-dependent hashes cannot be reconstructed after JSONB normalization.
    }
};
