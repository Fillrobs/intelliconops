<?php

namespace App\Services;

use App\Models\CloudTarget;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin HTTP client for the IntelliconOps Hyper-V Agent. All provider-specific
 * details (auth, TLS, endpoint paths) stay behind this class so the rest of the
 * app operates against the agent's controlled, purpose-built API.
 */
class HyperVClient
{
    public function __construct(private readonly CloudTarget $target) {}

    private function http()
    {
        return Http::withToken($this->target->configuration['bearer_token'] ?? '')
            ->acceptJson()
            ->timeout(30)
            ->withOptions(['verify' => (bool) ($this->target->configuration['verify_tls'] ?? true)]);
    }

    private function url(string $path): string
    {
        return rtrim($this->target->endpoint ?? '', '/').$path;
    }

    /** @return array<mixed> */
    private function request(string $method, string $path, array $data = []): array
    {
        $response = $this->http()->{$method}($this->url($path), $data);

        if ($response->failed()) {
            $detail = $response->json('detail');
            $message = is_array($detail)
                ? ($detail['message'] ?? json_encode($detail))
                : ($detail ?? "Agent returned HTTP {$response->status()}.");

            throw new RuntimeException($message);
        }

        return $response->json() ?? [];
    }

    public function health(): array
    {
        return $this->request('get', '/health');
    }

    public function host(): array
    {
        return $this->request('get', '/host');
    }

    public function listVms(): array
    {
        return $this->request('get', '/vms');
    }

    public function listSwitches(): array
    {
        return $this->request('get', '/switches');
    }

    public function listImages(): array
    {
        return $this->request('get', '/images');
    }

    public function createVm(array $payload): array
    {
        return $this->request('post', '/vms', $payload);
    }

    public function startVm(string $id): array
    {
        return $this->request('post', "/vms/{$id}/start");
    }

    public function stopVm(string $id): array
    {
        return $this->request('post', "/vms/{$id}/stop");
    }

    public function restartVm(string $id): array
    {
        return $this->request('post', "/vms/{$id}/restart");
    }

    public function deleteVm(string $id, bool $removeDisks = false): array
    {
        return $this->request('delete', "/vms/{$id}", ['remove_disks' => $removeDisks]);
    }
}
