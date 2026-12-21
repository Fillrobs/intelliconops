<?php

namespace App\Services;

use App\Models\CloudAccount;
use App\Models\CostLineItem;
use Illuminate\Support\Facades\Http;

/**
 * Imports actual cost data from Azure Cost Management via the Python worker.
 */
class CostExportService
{
    /**
     * Import costs for a cloud account and return summary.
     *
     * @return array{imported: int, total_cost: float, currency: string, days: int, error: ?string}
     */
    public function import(CloudAccount $account, int $days = 30): array
    {
        $response = Http::withToken(config('services.intelliconops_worker.token'))
            ->acceptJson()
            ->timeout(60)
            ->post(config('services.intelliconops_worker.url').'/v1/capabilities/cost-export', [
                'provider' => 'azure',
                'credentials' => [
                    'tenant_id' => $account->tenant_id,
                    'subscription_id' => $account->subscription_id,
                    'client_id' => $account->client_id,
                    'client_secret' => $account->credentials['client_secret'] ?? null,
                ],
                'days' => $days,
            ]);

        if ($response->failed()) {
            logger()->warning('CostExport: worker returned HTTP '.$response->status(), [
                'account' => $account->name,
                'body' => $response->body(),
            ]);

            return [
                'imported' => 0,
                'total_cost' => 0.0,
                'currency' => 'USD',
                'days' => $days,
                'error' => "Worker HTTP {$response->status()}",
            ];
        }

        $data = $response->json();

        if (! ($data['ok'] ?? false)) {
            return [
                'imported' => 0,
                'total_cost' => 0.0,
                'currency' => $data['currency'] ?? 'USD',
                'days' => $days,
                'error' => $data['error'] ?? 'Unknown worker error',
            ];
        }

        $imported = 0;

        foreach ($data['line_items'] ?? [] as $item) {
            if (empty($item['date']) || ($item['cost_usd'] ?? 0) == 0) {
                continue;
            }

            CostLineItem::updateOrCreate(
                [
                    'cloud_account_id' => $account->id,
                    'usage_date' => $item['date'],
                    'resource_id' => $item['resource_id'],
                    'service_name' => $item['service_name'],
                ],
                [
                    'service_category' => $item['service_category'] ?? null,
                    'resource_name' => $item['resource_name'],
                    'resource_group' => $item['resource_group'],
                    'region' => $item['region'],
                    'meter' => $item['meter'],
                    'unit_of_measure' => $item['unit_of_measure'],
                    'quantity' => $item['quantity'] ?? 0,
                    'cost_usd' => $item['cost_usd'] ?? 0,
                    'currency' => $item['currency'] ?? 'USD',
                    'tags' => $item['tags'],
                ]
            );
            $imported++;
        }

        return [
            'imported' => $imported,
            'total_cost' => (float) ($data['total_cost'] ?? 0),
            'currency' => $data['currency'] ?? 'USD',
            'days' => $days,
            'error' => null,
        ];
    }

    /**
     * Get cost summary grouped by service for a date range.
     */
    public function summary(int $cloudAccountId, string $from, string $to): array
    {
        return CostLineItem::forAccount($cloudAccountId)
            ->between($from, $to)
            ->selectRaw('service_name, SUM(cost_usd) as total_cost')
            ->groupBy('service_name')
            ->orderByDesc('total_cost')
            ->get()
            ->toArray();
    }

    /**
     * Get daily cost totals for a date range.
     */
    public function dailyTotals(int $cloudAccountId, string $from, string $to): array
    {
        return CostLineItem::forAccount($cloudAccountId)
            ->between($from, $to)
            ->selectRaw('usage_date, SUM(cost_usd) as total_cost')
            ->groupBy('usage_date')
            ->orderBy('usage_date')
            ->get()
            ->toArray();
    }
}
