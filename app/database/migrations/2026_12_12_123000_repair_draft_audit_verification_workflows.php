<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('blueprints')
            ->where('status', 'draft')
            ->orderBy('id')
            ->get()
            ->each(function (object $record): void {
                $workflow = $this->decode($record->workflow_definition ?? null, []);
                $maintenance = $this->decode($record->maintenance_actions ?? null, []);
                $originalWorkflow = $workflow;
                $originalMaintenance = $maintenance;

                $workflow = $this->repairWorkflow($workflow);
                foreach ($maintenance as &$action) {
                    if (! is_array($action) || ! is_array($action['workflow_definition'] ?? null)) {
                        continue;
                    }
                    $actionWorkflow = $action['workflow_definition'];
                    $repairedActionWorkflow = $this->repairWorkflow($actionWorkflow);
                    if ($repairedActionWorkflow !== $actionWorkflow) {
                        $action['workflow_definition'] = $repairedActionWorkflow;
                        $action['workflow_checksum'] = $this->checksum($repairedActionWorkflow);
                    }
                }
                unset($action);

                if ($workflow === $originalWorkflow && $maintenance === $originalMaintenance) {
                    return;
                }

                DB::table('blueprints')->where('id', $record->id)->update([
                    'workflow_definition' => json_encode($workflow, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'maintenance_actions' => json_encode($maintenance, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    'revision' => ((int) ($record->revision ?? 1)) + 1,
                    'bundle_checksum' => null,
                    'validation_status' => 'stale',
                    'validated_at' => null,
                    'validated_by' => null,
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        // This is a forward-only safety repair for editable drafts. Restoring
        // unsafe command syntax or an unsupported module would be incorrect.
    }

    private function repairWorkflow(array $workflow): array
    {
        if (! is_array($workflow['steps'] ?? null)) {
            return $workflow;
        }

        foreach ($workflow['steps'] as &$step) {
            if (! is_array($step) || ($step['type'] ?? null) !== 'ansible') {
                continue;
            }
            $playbook = $step['config']['playbook'] ?? null;
            if (! is_string($playbook)) {
                continue;
            }

            $playbook = preg_replace(
                '/^(\s*)ansible\.builtin\.command:\s*auditctl\s+-l\s*$/m',
                '$1ansible.builtin.command:'."\n".'$1  argv: ["auditctl", "-l"]',
                $playbook,
            ) ?? $playbook;

            $unsupportedReport = <<<'YAML'
    - name: Report reboot requirement
      ansible.builtin.debug:
        msg: "A reboot is required. Request a separate explicitly approved restart operation before considering patching complete."
      when: reboot_required.stat.exists
      changed_when: false
YAML;
            $structuredReport = <<<'YAML'
    - name: Record reboot requirement
      ansible.builtin.set_fact:
        intellicon_outputs:
          reboot_required: "{{ reboot_required.stat.exists | bool }}"
      changed_when: false
YAML;
            $step['config']['playbook'] = str_replace($unsupportedReport, $structuredReport, $playbook);
        }
        unset($step);

        return $workflow;
    }

    private function decode(mixed $value, array $default): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (! is_string($value) || $value === '') {
            return $default;
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : $default;
    }

    private function checksum(array $workflow): string
    {
        return hash('sha256', json_encode(
            $this->canonicalize($workflow),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
        }
        ksort($value, SORT_STRING);

        return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
    }
};
