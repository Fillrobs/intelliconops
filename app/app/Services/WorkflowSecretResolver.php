<?php

namespace App\Services;

use App\Models\WorkflowSecret;
use App\Support\Audit;
use RuntimeException;

class WorkflowSecretResolver
{
    public function resolve(string $reference): string
    {
        if (str_starts_with($reference, 'vault://')) {
            return $this->resolveVaultReference($reference);
        }
        if (str_starts_with($reference, 'env://')) {
            return $this->resolveEnvironmentReference($reference);
        }

        throw new RuntimeException('Unsupported workflow secret reference scheme.');
    }

    public function availableReferences(): array
    {
        return WorkflowSecret::query()
            ->where('active', true)
            ->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('name')
            ->get(['id', 'name', 'type'])
            ->map(fn (WorkflowSecret $secret) => ['reference' => $secret->reference(), 'type' => $secret->type])
            ->all();
    }

    private function resolveVaultReference(string $reference): string
    {
        $name = substr($reference, strlen('vault://'));
        $secret = WorkflowSecret::where('name', $name)->first();
        if (! $secret || ! $secret->isAvailable()) {
            throw new RuntimeException("Required workflow vault reference {$reference} is unavailable or expired.");
        }
        $value = $secret->value;
        WorkflowSecret::whereKey($secret->id)->increment('use_count', 1, ['last_used_at' => now()]);
        Audit::record('workflow_secret.used', $secret, null, [
            'id' => $secret->id,
            'name' => $secret->name,
            'version' => $secret->version,
            'reference' => $reference,
        ]);

        return $value;
    }

    private function resolveEnvironmentReference(string $reference): string
    {
        $environmentName = substr($reference, strlen('env://'));
        if (preg_match('/^WORKFLOW_SECRET_[A-Z0-9_]+$/', $environmentName) !== 1) {
            throw new RuntimeException('Environment secret references must use the WORKFLOW_SECRET_ prefix.');
        }
        $value = getenv($environmentName);
        if ($value === false || $value === '') {
            throw new RuntimeException("Required workflow secret reference {$reference} is unavailable.");
        }

        return $value;
    }
}
