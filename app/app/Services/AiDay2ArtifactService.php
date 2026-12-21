<?php

namespace App\Services;

use App\Models\AiDay2Artifact;
use App\Models\AiDay2Operation;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class AiDay2ArtifactService
{
    private const DISK = 'ai_day2_artifacts';

    private const MAX_BYTES = 1048576;

    private const VM_FACT_KEYS = [
        'hostname', 'fqdn', 'operating_system', 'kernel', 'architecture', 'vcpus',
        'memory_mb', 'default_ipv4', 'all_ipv4_addresses', 'interfaces', 'mounts',
        'virtualization_type', 'virtualization_role',
    ];

    public function storeVmFacts(AiDay2Operation $operation, array $payload): AiDay2Artifact
    {
        $facts = $payload['content'] ?? null;
        if (($payload['kind'] ?? null) !== 'vm_facts' || (int) ($payload['schema_version'] ?? 0) !== 1 || ! is_array($facts)) {
            throw new RuntimeException('The worker returned an unsupported artifact contract.');
        }

        $filename = $this->safeJsonFilename($payload['display_name'] ?? 'vm_stats.json');
        $unknown = array_diff(array_keys($facts), self::VM_FACT_KEYS);
        if ($unknown !== []) {
            throw new RuntimeException('The VM facts artifact contains fields outside the approved schema.');
        }
        foreach (self::VM_FACT_KEYS as $key) {
            if (! array_key_exists($key, $facts)) {
                throw new RuntimeException("The VM facts artifact is missing the required {$key} field.");
            }
        }

        $collectedAt = now();
        $document = [
            'schema' => 'vm_facts/v1',
            'source_vm_id' => $operation->vm_id,
            'collected_at' => $collectedAt->toIso8601String(),
            'facts' => $facts,
        ];
        $json = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        if (strlen($json) > self::MAX_BYTES) {
            throw new RuntimeException('The VM facts artifact exceeds the 1 MiB storage limit.');
        }
        if (preg_match('/(?i)(BEGIN [A-Z ]*PRIVATE KEY|\b(password|passwd|api[_ -]?key|access[_ -]?token|client[_ -]?secret)\b\s*[:=])/', $json)) {
            throw new RuntimeException('The VM facts artifact appears to contain prohibited secret material.');
        }

        $artifactId = (string) Str::orderedUuid();
        $key = "users/{$operation->user_id}/operations/{$operation->id}/{$artifactId}.json";
        $checksum = hash('sha256', $json);
        Storage::disk(self::DISK)->put($key, $json);

        try {
            $artifact = DB::transaction(function () use ($operation, $artifactId, $key, $filename, $json, $checksum, $collectedAt) {
                User::query()->whereKey($operation->user_id)->lockForUpdate()->firstOrFail();

                $activeUsage = (int) AiDay2Artifact::query()
                    ->where('owner_user_id', $operation->user_id)
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                    ->sum('size_bytes');
                $quota = (int) config('services.ai_day2.artifact_user_quota_bytes', 104857600);
                if ($activeUsage + strlen($json) > $quota) {
                    throw new RuntimeException('The private artifact storage quota for this user has been reached.');
                }

                if ($operation->artifacts()->count() >= (int) config('services.ai_day2.artifact_max_per_operation', 5)) {
                    throw new RuntimeException('The artifact limit for this operation has been reached.');
                }

                return AiDay2Artifact::create([
                    'id' => $artifactId,
                    'ai_day2_operation_id' => $operation->id,
                    'vm_id' => $operation->vm_id,
                    'owner_user_id' => $operation->user_id,
                    'kind' => 'vm_facts',
                    'schema_version' => 1,
                    'disk' => self::DISK,
                    'storage_key' => $key,
                    'display_name' => $filename,
                    'mime_type' => 'application/json',
                    'size_bytes' => strlen($json),
                    'sha256' => $checksum,
                    'metadata_json' => ['fact_categories' => ['system', 'hardware', 'network', 'filesystems', 'virtualization']],
                    'collected_at' => $collectedAt,
                    'expires_at' => $collectedAt->copy()->addDays((int) config('services.ai_day2.artifact_retention_days', 30)),
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk(self::DISK)->delete($key);
            throw $exception;
        }

        Audit::record('ai_day2.artifact_created', $artifact, null, [
            'operation_id' => $operation->id,
            'vm_id' => $operation->vm_id,
            'kind' => $artifact->kind,
            'size_bytes' => $artifact->size_bytes,
            'sha256' => $artifact->sha256,
            'expires_at' => $artifact->expires_at?->toIso8601String(),
        ]);

        return $artifact;
    }

    public function content(AiDay2Artifact $artifact): string
    {
        $content = Storage::disk($artifact->disk)->get($artifact->storage_key);
        if (strlen($content) !== $artifact->size_bytes || ! hash_equals($artifact->sha256, hash('sha256', $content))) {
            throw new RuntimeException('The stored artifact failed its integrity check.');
        }

        return $content;
    }

    public function delete(AiDay2Artifact $artifact, string $event = 'ai_day2.artifact_deleted'): void
    {
        Storage::disk($artifact->disk)->delete($artifact->storage_key);
        Audit::record($event, $artifact, $artifact->only(['id', 'ai_day2_operation_id', 'vm_id', 'kind', 'size_bytes', 'sha256']));
        $artifact->delete();
    }

    public function pruneExpired(): int
    {
        $count = 0;
        AiDay2Artifact::whereNotNull('expires_at')->where('expires_at', '<=', now())->eachById(function (AiDay2Artifact $artifact) use (&$count) {
            $this->delete($artifact, 'ai_day2.artifact_expired');
            $count++;
        }, 100);

        return $count;
    }

    private function safeJsonFilename(mixed $filename): string
    {
        if (! is_string($filename) || ! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,119}\.json$/', $filename)) {
            throw new RuntimeException('Artifact filenames must be a simple JSON filename without paths or additional extensions.');
        }

        return $filename;
    }
}
