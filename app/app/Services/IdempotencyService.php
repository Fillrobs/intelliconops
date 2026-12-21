<?php

namespace App\Services;

use App\Enums\JobStatus;
use App\Models\ProvisioningJob;
use Illuminate\Support\Facades\DB;

class IdempotencyService
{
    /**
     * Terminal statuses: jobs in these states should not block new requests.
     */
    public const TERMINAL_STATUSES = [
        JobStatus::Succeeded->value,
        JobStatus::Failed->value,
        JobStatus::Rejected->value,
        JobStatus::Cancelled->value,
    ];

    /**
     * Generate a deterministic idempotency key for a VM operation.
     *
     * The key is a SHA-256 hash of provider, VM identifier, action and
     * a content fingerprint so that semantically identical requests
     * produce the same key.
     */
    public function key(int $vmId, string $action, array $requestFingerprint): string
    {
        $canonical = json_encode([
            'vm_id' => $vmId,
            'action' => $action,
            'fingerprint' => $this->fingerprint($requestFingerprint),
        ], JSON_THROW_ON_ERROR);

        return hash('sha256', $canonical);
    }

    /**
     * Create a content fingerprint that is order-independent for
     * associative sections of the request.
     */
    public function fingerprint(array $data): string
    {
        $normalised = [];

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                ksort($value);
                $normalised[$key] = $value;
            } else {
                $normalised[$key] = $value;
            }
        }

        ksort($normalised);

        return hash('sha256', serialize($normalised));
    }

    /**
     * Check whether an equivalent job is already in flight for the
     * same virtual machine and action.
     *
     * Returns the existing job if found, null otherwise.
     */
    public function findInFlight(int $vmId, string $action): ?ProvisioningJob
    {
        return ProvisioningJob::query()
            ->where('virtual_machine_id', $vmId)
            ->where('action', $action)
            ->whereNotIn('status', self::TERMINAL_STATUSES)
            ->first();
    }

    /**
     * Atomically create a job with an idempotency key or return the
     * existing job if one with the same key already exists.
     *
     * Uses a database transaction with a row-level lock to prevent
     * races between concurrent submissions.
     *
     * @return array{0: ProvisioningJob, 1: bool} [job, wasCreated]
     */
    public function firstOrCreate(array $attributes, array $requestFingerprint): array
    {
        $key = $this->key(
            $attributes['virtual_machine_id'],
            $attributes['action'],
            $requestFingerprint,
        );

        // Quick path: check for an in-flight (non-terminal) job with the same key.
        $existing = ProvisioningJob::query()
            ->where('idempotency_key', $key)
            ->whereNotIn('status', self::TERMINAL_STATUSES)
            ->first();
        if ($existing) {
            return [$existing, false];
        }

        // Check for any in-flight job for the same VM + action
        $inFlight = $this->findInFlight(
            $attributes['virtual_machine_id'],
            $attributes['action'],
        );
        if ($inFlight && $inFlight->idempotency_key) {
            return [$inFlight, false];
        }

        return DB::transaction(function () use ($attributes, $key, $inFlight) {
            // Re-check under transaction to prevent TOCTOU races.
            $existing = ProvisioningJob::query()
                ->where('idempotency_key', $key)
                ->whereNotIn('status', self::TERMINAL_STATUSES)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                return [$existing, false];
            }

            // Purge stale idempotency keys from terminal jobs so the unique
            // constraint doesn't block a legitimate new request.
            ProvisioningJob::query()
                ->where('idempotency_key', $key)
                ->whereIn('status', self::TERMINAL_STATUSES)
                ->update(['idempotency_key' => null]);

            // If there's an existing in-flight job without an idempotency key
            // (migrated data), re-check under lock and absorb the duplicate.
            if ($inFlight) {
                $inFlight = ProvisioningJob::query()
                    ->where('virtual_machine_id', $attributes['virtual_machine_id'])
                    ->where('action', $attributes['action'])
                    ->whereNotIn('status', self::TERMINAL_STATUSES)
                    ->lockForUpdate()
                    ->first();

                if ($inFlight) {
                    // Backfill idempotency key on the existing job.
                    if (! $inFlight->idempotency_key) {
                        $inFlight->update(['idempotency_key' => $key]);
                    }

                    return [$inFlight, false];
                }
            }

            $job = ProvisioningJob::create(array_merge($attributes, [
                'idempotency_key' => $key,
            ]));

            return [$job, true];
        }, 5);
    }
}
