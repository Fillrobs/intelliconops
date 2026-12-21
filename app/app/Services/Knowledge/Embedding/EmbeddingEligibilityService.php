<?php

namespace App\Services\Knowledge\Embedding;

use App\Models\KnowledgeSourceRevision;
use App\Services\Promotion\PromotionSecretScanner;

/**
 * Destination eligibility for embedding (ADR 0003).
 *
 * A chunk is eligible only when its source revision is approved, classified
 * as permitted and within the configured rollout scope. Denied, unknown,
 * non-approved and out-of-scope content fails closed before provider egress.
 */
class EmbeddingEligibilityService
{
    public function __construct(
        private readonly PromotionSecretScanner $secretScanner,
        private readonly EmbeddingRolloutScope $rolloutScope,
    ) {}

    public function evaluate(string $classification, ?string $state = null): EmbeddingEligibility
    {
        $classification = $this->normalise($classification);
        $policyVersion = (string) config('knowledge-embedding.eligibility.policy_version', '1.0.0');

        if ($state !== null && $this->normalise($state) !== KnowledgeSourceRevision::APPROVED) {
            return EmbeddingEligibility::blocked($classification, 'not_approved', $policyVersion);
        }

        $permitted = $this->values(config('knowledge-embedding.eligibility.permitted', []));
        $denied = $this->values(config('knowledge-embedding.eligibility.denied', []));
        $unknownIsDenied = (bool) config('knowledge-embedding.eligibility.unknown_is_denied', true);

        if (in_array($classification, $denied, true)) {
            return EmbeddingEligibility::blocked($classification, 'classification_denied', $policyVersion);
        }

        if (in_array($classification, $permitted, true)) {
            return EmbeddingEligibility::allowed($classification, $policyVersion);
        }

        return $unknownIsDenied
            ? EmbeddingEligibility::blocked($classification, 'unknown_classification', $policyVersion)
            : EmbeddingEligibility::allowed($classification, $policyVersion);
    }

    public function forRevision(KnowledgeSourceRevision $revision): EmbeddingEligibility
    {
        $eligibility = $this->evaluate((string) $revision->data_classification, (string) $revision->state);
        if (! $eligibility->eligible) {
            return $eligibility;
        }
        if ($revision->valid_from?->isFuture() || $revision->valid_until?->isPast()) {
            return EmbeddingEligibility::blocked($eligibility->classification, 'outside_validity_window', $eligibility->policyVersion);
        }

        $revision->loadMissing('source');
        if (! $revision->source
            || $revision->source->trashed()
            || (int) $revision->source->current_revision_id !== (int) $revision->id) {
            return EmbeddingEligibility::blocked($eligibility->classification, 'not_current_revision', $eligibility->policyVersion);
        }
        if (! $revision->source->is_approved) {
            return EmbeddingEligibility::blocked($eligibility->classification, 'not_approved', $eligibility->policyVersion);
        }
        if ($this->secretScanner->scan((string) $revision->content) !== []) {
            return EmbeddingEligibility::blocked($eligibility->classification, 'sensitive_content_detected', $eligibility->policyVersion);
        }
        try {
            $scopeAllowed = $this->rolloutScope->allowsRevision($revision);
        } catch (EmbeddingRolloutScopeException) {
            return EmbeddingEligibility::blocked($eligibility->classification, 'rollout_scope_configuration_invalid', $eligibility->policyVersion);
        }
        if (! $scopeAllowed) {
            return EmbeddingEligibility::blocked($eligibility->classification, 'rollout_scope_not_enabled', $eligibility->policyVersion);
        }

        return $eligibility;
    }

    public function approvedDocumentInput(KnowledgeSourceRevision $revision, ?string $text = null): ApprovedEmbeddingInput
    {
        $text ??= (string) $revision->content;

        return ApprovedEmbeddingInput::fromDecision(
            $text,
            'document',
            $this->forRevision($revision),
        );
    }

    public function forQuery(string $prompt, string $classification = 'approved_internal'): EmbeddingEligibility
    {
        $eligibility = $this->evaluate($classification);
        if (! $eligibility->eligible) {
            return $eligibility;
        }
        $prompt = trim($prompt);
        if ($prompt === '' || mb_strlen($prompt) > (int) config('knowledge-embedding.eligibility.max_query_characters', 4000)) {
            return EmbeddingEligibility::blocked($eligibility->classification, 'invalid_query_length', $eligibility->policyVersion);
        }
        if ($this->secretScanner->scan($prompt) !== []) {
            return EmbeddingEligibility::blocked($eligibility->classification, 'sensitive_content_detected', $eligibility->policyVersion);
        }

        return $eligibility;
    }

    public function approvedQueryInput(string $prompt, string $classification = 'approved_internal'): ApprovedEmbeddingInput
    {
        return ApprovedEmbeddingInput::fromDecision(
            trim($prompt),
            'query',
            $this->forQuery($prompt, $classification),
        );
    }

    public function forPreparedInput(ApprovedEmbeddingInput $input): EmbeddingEligibility
    {
        $eligibility = $this->evaluate($input->classification);
        if (! $eligibility->eligible) {
            return $eligibility;
        }
        if ($input->kind === 'query'
            && ($input->text === ''
                || mb_strlen($input->text) > (int) config('knowledge-embedding.eligibility.max_query_characters', 4000))) {
            return EmbeddingEligibility::blocked($eligibility->classification, 'invalid_query_length', $eligibility->policyVersion);
        }
        if ($this->secretScanner->scan($input->text) !== []) {
            return EmbeddingEligibility::blocked($eligibility->classification, 'sensitive_content_detected', $eligibility->policyVersion);
        }

        return $eligibility;
    }

    /** @param mixed $values @return array<int, string> */
    private function values(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (mixed $value): string => $this->normalise((string) $value),
            $values,
        ), fn (string $value): bool => $value !== ''));
    }

    private function normalise(string $value): string
    {
        return trim(mb_strtolower($value));
    }
}
