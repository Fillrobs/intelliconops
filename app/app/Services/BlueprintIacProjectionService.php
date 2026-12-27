<?php

namespace App\Services;

use App\Models\Blueprint;
use App\Models\BlueprintChangeReview;
use App\Models\BlueprintVersion;

class BlueprintIacProjectionService
{
    public function __construct(private readonly IacModuleCatalog $catalogue) {}

    public function forDraft(Blueprint $blueprint, array $source): array
    {
        return $this->project($source, [
            'kind' => 'draft',
            'blueprint_id' => $blueprint->id,
            'revision' => $blueprint->revision,
        ], route('blueprints.studio.module-source', $blueprint));
    }

    public function forVersion(BlueprintVersion $version, array $source): array
    {
        return $this->project($source, [
            'kind' => 'version',
            'blueprint_id' => $version->blueprint_id,
            'version_id' => $version->id,
            'approval_review_id' => $version->approved_review_id,
        ], route('blueprints.versions.module-source', [$version->blueprint, $version->version]));
    }

    public function forReview(BlueprintChangeReview $review, array $source): array
    {
        return $this->project($source, [
            'kind' => 'review',
            'blueprint_id' => $review->blueprint_id,
            'review_id' => $review->id,
            'revision' => $review->revision,
        ], route('blueprints.reviews.module-source', $review));
    }

    private function project(array $source, array $identity, ?string $sourceUrl): array
    {
        $spec = $source['spec'] ?? [];
        $workflowSteps = $spec['workflow_definition']['steps'] ?? [];
        $workflows = [['context' => 'provisioning', 'label' => 'Provisioning workflow', 'steps' => is_array($workflowSteps) ? $workflowSteps : []]];
        foreach ($spec['maintenance_actions'] ?? [] as $action) {
            if (! is_array($action)) {
                continue;
            }
            $workflows[] = [
                'context' => 'maintenance:'.($action['key'] ?? 'unknown'),
                'label' => $action['label'] ?? $action['key'] ?? 'Maintenance action',
                'steps' => is_array($action['workflow_definition']['steps'] ?? null)
                    ? $action['workflow_definition']['steps']
                    : [],
            ];
        }
        $sequence = [];
        $opentofu = [];
        foreach ($workflows as $workflow) {
            foreach ($workflow['steps'] as $index => $step) {
                if (! is_array($step)) {
                    continue;
                }
                $sequence[] = [
                    'context' => $workflow['context'],
                    'context_label' => $workflow['label'],
                    'position' => $index + 1,
                    'key' => $step['key'] ?? null,
                    'name' => $step['name'] ?? $step['key'] ?? 'Unnamed step',
                    'type' => $step['type'] ?? null,
                    'depends_on' => array_values($step['depends_on'] ?? []),
                ];
                if (($step['type'] ?? null) !== 'opentofu') {
                    continue;
                }
                $config = is_array($step['config'] ?? null) ? $step['config'] : [];
                $moduleKey = is_string($config['module_key'] ?? null) ? $config['module_key'] : null;
                $moduleVersion = is_string($config['module_version'] ?? null) ? $config['module_version'] : null;
                $module = $moduleKey && $moduleVersion
                    ? $this->catalogue->find($moduleKey, $moduleVersion)
                    : null;
                $moduleInputs = collect($module['inputs'] ?? [])->keyBy('name');
                $checksum = $config['module_source_checksum'] ?? null;
                $notes = is_array($step['input_notes'] ?? null) ? $step['input_notes'] : [];
                $inputs = is_array($config['inputs'] ?? null) ? $config['inputs'] : [];
                $opentofu[] = [
                    'context' => $workflow['context'],
                    'context_label' => $workflow['label'],
                    'position' => $index + 1,
                    'key' => $step['key'] ?? null,
                    'name' => $step['name'] ?? $step['key'] ?? 'Unnamed OpenTofu step',
                    'depends_on' => array_values($step['depends_on'] ?? []),
                    'module_key' => $moduleKey,
                    'module_version' => $moduleVersion,
                    'module_available' => $module !== null,
                    'provider' => $module['provider'] ?? null,
                    'description' => $module['description'] ?? null,
                    'risk' => $module['risk'] ?? null,
                    'source_directory' => $moduleKey && $moduleVersion
                        ? 'automation/opentofu/modules/'.$moduleKey.'/'.$moduleVersion.'/'
                        : null,
                    'source_checksum' => IacModuleSourceService::validChecksum($checksum) ? $checksum : null,
                    'source_pinned' => IacModuleSourceService::validChecksum($checksum),
                    'source_status' => IacModuleSourceService::validChecksum($checksum)
                        ? 'pinned'
                        : 'not_pinned',
                    'source_url' => $sourceUrl && $moduleKey && $moduleVersion
                        ? $sourceUrl.'?'.http_build_query([
                            'module_key' => $moduleKey,
                            'module_version' => $moduleVersion,
                        ], '', '&', PHP_QUERY_RFC3986)
                        : null,
                    'inputs' => collect(array_unique(array_merge(
                        array_keys($inputs),
                        $moduleInputs->keys()->all(),
                    )))->map(fn (string $name) => [
                        'name' => $name,
                        'binding_present' => array_key_exists($name, $inputs),
                        'binding' => $inputs[$name] ?? null,
                        'required' => (bool) data_get($moduleInputs->get($name), 'required', false),
                        'description' => data_get($moduleInputs->get($name), 'description'),
                        'internal_note' => $notes[$name] ?? null,
                    ])->values()->all(),
                    'outputs' => array_values($module['outputs'] ?? array_keys($step['outputs'] ?? [])),
                ];
            }
        }

        return [
            'identity' => $identity,
            'blueprint_name' => $source['metadata']['name'] ?? null,
            'blueprint_version' => $source['metadata']['version'] ?? null,
            'provider' => $spec['provider'] ?? null,
            'workflow_sequence' => $sequence,
            'steps' => $opentofu,
            'step_count' => count($opentofu),
            'all_sources_pinned' => collect($opentofu)->every(
                fn (array $step) => $step['source_pinned']
            ),
        ];
    }
}
