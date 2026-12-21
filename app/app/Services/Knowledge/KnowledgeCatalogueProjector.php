<?php

namespace App\Services\Knowledge;

use App\Models\Blueprint;
use App\Models\KnowledgeAssertion;
use App\Models\KnowledgeConcept;
use App\Models\User;
use App\Services\AutomationContractCatalog;
use App\Services\BlueprintCapabilityIndex;
use App\Services\IacModuleCatalog;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Deterministic projection of the governed platform catalogues (approved IaC
 * modules, published Blueprint versions, and the versioned automation contract
 * catalogue of workflow step types, Day-2 actions, and validators) into
 * catalogue-origin ontology concepts and assertions. Every record goes through
 * KnowledgeOntologyService, so vocabulary, provenance, and scope rules still
 * apply; re-runs are idempotent, and catalogue facts that disappear from the
 * catalogues are withdrawn (assertions) or deprecated (entity concepts) on sync.
 */
class KnowledgeCatalogueProjector
{
    /** Concept types that mirror one catalogue entry and are deprecated when it leaves. */
    private const ENTITY_TYPES = ['iac_module', 'blueprint', 'workflow_step_type', 'validation_rule', 'action'];

    public function __construct(
        private readonly KnowledgeOntologyService $ontology,
        private readonly IacModuleCatalog $modules,
        private readonly BlueprintCapabilityIndex $blueprints,
        private readonly AutomationContractCatalog $contracts,
    ) {}

    /**
     * Synchronise the ontology with the current catalogue contents.
     *
     * @return array{concepts_created: int, concepts_approved: int, concepts_deprecated: int, assertions_created: int, assertions_approved: int, assertions_withdrawn: int, skipped: int, errors: array<int, string>}
     */
    public function sync(User $user, bool $dryRun = false): array
    {
        if (! $user->hasPermission('knowledge.ontology.manage')) {
            throw new AuthorizationException('Synchronising catalogue projections requires knowledge.ontology.manage.');
        }

        $plan = $this->plan();
        $summary = [
            'concepts_created' => 0,
            'concepts_approved' => 0,
            'concepts_deprecated' => 0,
            'assertions_created' => 0,
            'assertions_approved' => 0,
            'assertions_withdrawn' => 0,
            'skipped' => 0,
            'errors' => [],
        ];

        $this->applyConcepts($plan['concepts'], $user, $dryRun, $summary);
        $desiredChecksums = $this->applyAssertions($plan['assertions'], $user, $dryRun, $summary);
        $this->withdrawStaleAssertions($desiredChecksums, $user, $dryRun, $summary);
        $this->deprecateStaleConcepts(array_keys($plan['concepts']), $user, $dryRun, $summary);

        return $summary;
    }

    /**
     * The desired catalogue projection, computed without touching the ontology.
     *
     * @return array{concepts: array<string, array<string, mixed>>, assertions: array<int, array{subject_key: string, predicate: string, object_key: string, origin_version: string}>}
     */
    public function plan(): array
    {
        $concepts = [];
        $assertions = [];

        foreach ($this->modules->all() as $module) {
            $originVersion = "iac-module:{$module['module_key']}@{$module['module_version']}";
            $moduleKey = "iac-module:{$module['module_key']}@{$module['module_version']}";
            $providerKey = "provider:{$module['provider']}";
            $osKey = "os:{$module['os_family']}";

            $this->addConcept($concepts, $moduleKey, 'iac_module', "{$module['module_key']} {$module['module_version']}", $module['description'], $originVersion);
            $this->addConcept($concepts, $providerKey, 'provider', Str::headline($module['provider']), null, $originVersion);
            $this->addConcept($concepts, $osKey, 'operating_system', Str::headline($module['os_family']), null, $originVersion);

            $assertions[] = ['subject_key' => $moduleKey, 'predicate' => 'COMPATIBLE_WITH', 'object_key' => $providerKey, 'origin_version' => $originVersion];
            $assertions[] = ['subject_key' => $moduleKey, 'predicate' => 'COMPATIBLE_WITH', 'object_key' => $osKey, 'origin_version' => $originVersion];

            foreach ($module['capabilities'] as $capability) {
                $capabilityKey = "capability:{$capability}";
                $this->addConcept($concepts, $capabilityKey, 'capability', Str::headline($capability), null, $originVersion);
                $assertions[] = ['subject_key' => $moduleKey, 'predicate' => 'IMPLEMENTS', 'object_key' => $capabilityKey, 'origin_version' => $originVersion];
            }

            $assertions[] = [
                'subject_key' => $moduleKey,
                'predicate' => 'VALIDATED_BY',
                'object_key' => 'validation-rule:'.AutomationContractCatalog::MODULE_VALIDATOR,
                'origin_version' => $this->contracts->originVersion(),
            ];
        }

        $contractVersion = $this->contracts->originVersion();
        foreach ($this->contracts->validators() as $slug => $validator) {
            $this->addConcept($concepts, "validation-rule:{$slug}", 'validation_rule', $validator['label'], $validator['description'], $contractVersion);
        }
        foreach ($this->contracts->workflowStepTypes() as $type => $stepType) {
            $stepKey = "workflow-step:{$type}";
            $this->addConcept($concepts, $stepKey, 'workflow_step_type', $stepType['label'], $stepType['description'], $contractVersion);
            $assertions[] = ['subject_key' => $stepKey, 'predicate' => 'VALIDATED_BY', 'object_key' => "validation-rule:{$stepType['validator']}", 'origin_version' => $contractVersion];
        }
        foreach ($this->contracts->day2Actions() as $action => $contract) {
            $actionKey = "action:{$action}";
            $osKey = "os:{$contract['os_family']}";
            $this->addConcept($concepts, $actionKey, 'action', $contract['label'], "AI Day-2 action executed by the {$contract['engine']} engine.", $contractVersion);
            $this->addConcept($concepts, $osKey, 'operating_system', Str::headline($contract['os_family']), null, $contractVersion);
            $assertions[] = ['subject_key' => $actionKey, 'predicate' => 'COMPATIBLE_WITH', 'object_key' => $osKey, 'origin_version' => $contractVersion];
        }

        $providers = Blueprint::query()
            ->where('status', 'published')
            ->distinct()
            ->orderBy('provider')
            ->pluck('provider');
        foreach ($providers as $provider) {
            $providerKey = "provider:{$provider}";
            foreach ($this->blueprints->catalogue($provider) as $blueprint) {
                $originVersion = "blueprint-version:{$blueprint['blueprint_version_id']}";
                $blueprintKey = 'blueprint:'.Str::lower($blueprint['name']);

                $this->addConcept($concepts, $blueprintKey, 'blueprint', $blueprint['label'], $blueprint['description'] ?: null, $originVersion);
                $this->addConcept($concepts, $providerKey, 'provider', Str::headline($provider), null, $originVersion);
                $assertions[] = ['subject_key' => $blueprintKey, 'predicate' => 'COMPATIBLE_WITH', 'object_key' => $providerKey, 'origin_version' => $originVersion];
            }
        }

        return ['concepts' => $concepts, 'assertions' => $assertions];
    }

    /** @param array<string, array<string, mixed>> $concepts */
    private function addConcept(array &$concepts, string $key, string $type, string $label, ?string $description, string $originVersion): void
    {
        // First catalogue entry to declare a shared concept provides its provenance.
        $concepts[$key] ??= [
            'key' => $key,
            'concept_type' => $type,
            'label' => $label,
            'description' => $description,
            'origin' => 'catalogue',
            'origin_version' => $originVersion,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $concepts
     * @param  array{errors: array<int, string>}  $summary
     */
    private function applyConcepts(array $concepts, User $user, bool $dryRun, array &$summary): void
    {
        $existing = KnowledgeConcept::query()
            ->whereIn('key', array_keys($concepts))
            ->get()
            ->keyBy('key');

        foreach ($concepts as $key => $attributes) {
            $concept = $existing->get($key);

            if (! $concept) {
                $summary['concepts_created']++;
                if (! $dryRun) {
                    $this->guard($summary, "concept [{$key}]", function () use ($attributes, $user): void {
                        $concept = $this->ontology->proposeConcept($attributes, $user);
                        $this->ontology->approveConcept($concept, $user);
                    }, $summary['concepts_created']);
                }

                continue;
            }

            if ($concept->state === KnowledgeConcept::PROPOSED && $concept->origin === 'catalogue') {
                $summary['concepts_approved']++;
                if (! $dryRun) {
                    $this->guard($summary, "concept [{$key}]", fn () => $this->ontology->approveConcept($concept, $user), $summary['concepts_approved']);
                }

                continue;
            }

            if ($concept->state === KnowledgeConcept::DEPRECATED) {
                $summary['errors'][] = "Concept [{$key}] is deprecated but has returned to a catalogue; resolve it manually.";

                continue;
            }

            $summary['skipped']++;
        }
    }

    /**
     * @param  array<int, array{subject_key: string, predicate: string, object_key: string, origin_version: string}>  $assertions
     * @param  array{errors: array<int, string>}  $summary
     * @return array<int, string> desired triple checksums
     */
    private function applyAssertions(array $assertions, User $user, bool $dryRun, array &$summary): array
    {
        $keys = collect($assertions)
            ->flatMap(fn (array $triple) => [$triple['subject_key'], $triple['object_key']])
            ->unique()
            ->values();
        $concepts = KnowledgeConcept::query()->whereIn('key', $keys)->get()->keyBy('key');

        $desired = [];
        foreach ($assertions as $triple) {
            $checksum = $this->ontology->tripleChecksum($triple['subject_key'], $triple['predicate'], $triple['object_key'], null);
            $desired[] = $checksum;

            $subject = $concepts->get($triple['subject_key']);
            $object = $concepts->get($triple['object_key']);
            $label = "assertion [{$triple['subject_key']} {$triple['predicate']} {$triple['object_key']}]";
            if ($dryRun && (! $subject || ! $object)) {
                // The concepts are only created by a real run; assume they will exist.
                $summary['assertions_created']++;

                continue;
            }
            if (! $this->conceptUsable($subject, $dryRun) || ! $this->conceptUsable($object, $dryRun)) {
                $summary['errors'][] = "Skipped {$label}: both concepts must exist and be approved.";

                continue;
            }

            $active = KnowledgeAssertion::query()
                ->where('checksum', $checksum)
                ->whereIn('state', [KnowledgeAssertion::PROPOSED, KnowledgeAssertion::APPROVED])
                ->first();

            if ($active && $active->state === KnowledgeAssertion::APPROVED) {
                $summary['skipped']++;

                continue;
            }

            if ($active && $active->origin === 'catalogue') {
                $summary['assertions_approved']++;
                if (! $dryRun) {
                    $this->guard($summary, $label, fn () => $this->ontology->approveAssertion($active, $user), $summary['assertions_approved']);
                }

                continue;
            }

            if ($active) {
                // A manual proposal for the same triple stays under manual review.
                $summary['skipped']++;

                continue;
            }

            $summary['assertions_created']++;
            if (! $dryRun) {
                $this->guard($summary, $label, function () use ($triple, $subject, $object, $user): void {
                    $assertion = $this->ontology->proposeAssertion([
                        'subject_concept_id' => $subject->id,
                        'predicate' => $triple['predicate'],
                        'object_concept_id' => $object->id,
                        'origin' => 'catalogue',
                        'origin_version' => $triple['origin_version'],
                    ], $user);
                    $this->ontology->approveAssertion($assertion, $user);
                }, $summary['assertions_created']);
            }
        }

        return $desired;
    }

    /** A concept an assertion can be published against (now, or after this run approves it). */
    private function conceptUsable(?KnowledgeConcept $concept, bool $dryRun): bool
    {
        if (! $concept) {
            return false;
        }

        return $concept->state === KnowledgeConcept::APPROVED
            || ($dryRun && $concept->state === KnowledgeConcept::PROPOSED && $concept->origin === 'catalogue');
    }

    /**
     * @param  array<int, string>  $desiredChecksums
     * @param  array{errors: array<int, string>}  $summary
     */
    private function withdrawStaleAssertions(array $desiredChecksums, User $user, bool $dryRun, array &$summary): void
    {
        $stale = KnowledgeAssertion::query()
            ->where('origin', 'catalogue')
            ->where('state', KnowledgeAssertion::APPROVED)
            ->whereNotIn('checksum', $desiredChecksums)
            ->get();

        foreach ($stale as $assertion) {
            $summary['assertions_withdrawn']++;
            if (! $dryRun) {
                $label = "assertion [{$assertion->checksum}]";
                $this->guard($summary, $label, fn () => $this->ontology->withdrawAssertion($assertion, $user), $summary['assertions_withdrawn']);
            }
        }
    }

    /**
     * @param  array<int, string>  $desiredKeys
     * @param  array{errors: array<int, string>}  $summary
     */
    private function deprecateStaleConcepts(array $desiredKeys, User $user, bool $dryRun, array &$summary): void
    {
        // Shared vocabulary concepts (providers, capabilities, operating
        // systems) are kept; only entity projections follow their catalogue.
        $stale = KnowledgeConcept::query()
            ->where('origin', 'catalogue')
            ->where('state', KnowledgeConcept::APPROVED)
            ->whereIn('concept_type', self::ENTITY_TYPES)
            ->whereNotIn('key', $desiredKeys)
            ->get();

        foreach ($stale as $concept) {
            $summary['concepts_deprecated']++;
            if (! $dryRun) {
                $this->guard($summary, "concept [{$concept->key}]", fn () => $this->ontology->deprecateConcept($concept, $user), $summary['concepts_deprecated']);
            }
        }
    }

    /**
     * Apply one record, converting governance rejections into reported errors
     * so a single bad record never aborts the deterministic sync.
     *
     * @param  array{errors: array<int, string>}  $summary
     */
    private function guard(array &$summary, string $label, callable $action, int &$counter): void
    {
        try {
            $action();
        } catch (ValidationException $exception) {
            $counter--;
            $summary['errors'][] = "Failed {$label}: ".collect($exception->errors())->flatten()->implode(' ');
        }
    }
}
