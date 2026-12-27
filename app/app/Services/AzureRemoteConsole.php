<?php

namespace App\Services;

use App\Models\VirtualMachine;
use App\Support\TraceContext;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AzureRemoteConsole
{
    public function execute(VirtualMachine $virtualMachine, string $command): string
    {
        $virtualMachine->loadMissing('cloudAccount');
        $account = $virtualMachine->cloudAccount;
        $ctx = app(TraceContext::class);

        $response = app(WorkerExecutionGrantService::class)->post(
            Http::withToken(config('services.intelliconops_worker.token'))
            ->acceptJson()
            ->withHeaders($ctx->propagationHeaders())
            ->timeout(55),
            '/v1/vms/run-command',
            [
                'provider' => 'azure',
                'credentials' => [
                    'tenant_id' => $account->tenant_id,
                    'subscription_id' => $account->subscription_id,
                    'client_id' => $account->client_id,
                    'client_secret' => $account->credentials['client_secret'] ?? null,
                ],
                'resource_group' => $virtualMachine->resource_group_name,
                'vm_name' => $virtualMachine->name,
                'command' => $command,
            ],
        );

        if ($response->failed()) {
            $detail = $response->json('detail');
            $code = is_array($detail) ? ($detail['code'] ?? null) : null;
            $message = is_array($detail) ? ($detail['message'] ?? null) : $detail;
            $summary = collect([$code, $message])->filter()->implode(': ');

            throw new RuntimeException($summary ?: "Cloud worker returned HTTP {$response->status()}.");
        }

        return (string) $response->json('output', 'Command completed without output.');
    }
}
