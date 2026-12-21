<?php

namespace App\Services;

use App\Models\CloudAccount;
use Illuminate\Support\Facades\Http;

/**
 * Fetches price estimates from the Python worker's Azure Retail Prices
 * integration.
 */
class CostEstimateService
{
    /**
     * Estimate monthly cost for a VM configuration.
     *
     * @return array{total_monthly: float, currency: string, breakdown: array, price_type: string, disclaimer: string}
     */
    public function estimate(CloudAccount $account, string $region, string $size, int $osDiskGb, int $hours = 730): array
    {
        if ($account->provider === 'mock') {
            return [
                'total_monthly' => 0,
                'currency' => 'USD',
                'breakdown' => [],
                'price_type' => 'unavailable',
                'disclaimer' => 'No cloud cost for simulator accounts.',
            ];
        }

        if ($account->provider === 'gcp') {
            return $this->gcpEstimate($region, $size, $osDiskGb, $hours);
        }

        if ($account->provider === 'aws') {
            return $this->awsEstimate($region, $size, $osDiskGb, $hours);
        }

        $response = Http::withToken(config('services.intelliconops_worker.token'))
            ->acceptJson()
            ->timeout(30)
            ->post(config('services.intelliconops_worker.url').'/v1/capabilities/estimate-price', [
                'provider' => $account->provider,
                'credentials' => [
                    'tenant_id' => $account->tenant_id,
                    'subscription_id' => $account->subscription_id,
                    'client_id' => $account->client_id,
                    'client_secret' => $account->credentials['client_secret'] ?? null,
                ],
                'region' => strtolower($region),
                'size' => $size,
                'os_disk_gb' => $osDiskGb,
                'hours' => $hours,
            ]);

        if ($response->failed()) {
            logger()->warning('CostEstimateService: worker returned '.$response->status(), [
                'body' => $response->body(),
            ]);

            return [
                'total_monthly' => 0,
                'currency' => 'USD',
                'breakdown' => [],
                'price_type' => 'unavailable',
                'disclaimer' => 'Cost estimate unavailable.',
            ];
        }

        $data = $response->json();

        return [
            'total_monthly' => (float) ($data['total_monthly'] ?? 0),
            'currency' => (string) ($data['currency'] ?? 'USD'),
            'breakdown' => (array) ($data['breakdown'] ?? []),
            'price_type' => (string) ($data['price_type'] ?? 'retail'),
            'disclaimer' => (string) ($data['disclaimer'] ?? ''),
        ];
    }

    /**
     * Hardcoded GCP on-demand pricing (us-central1 base, ~10% variance by region).
     *
     * @return array{total_monthly: float, currency: string, breakdown: array, price_type: string, disclaimer: string}
     */
    private function gcpEstimate(string $region, string $size, int $osDiskGb, int $hours): array
    {
        $pricing = [
            'e2-micro' => 0.008,
            'e2-small' => 0.017,
            'e2-medium' => 0.034,
            'e2-standard-2' => 0.067,
            'e2-standard-4' => 0.134,
            'n2-standard-2' => 0.097,
            'n2-standard-4' => 0.194,
        ];

        $hourly = $pricing[$size] ?? 0.01;
        $computeMonthly = $hourly * $hours;
        // pd-balanced: $0.10/GB/month
        $diskMonthly = $osDiskGb * 0.10;

        return [
            'total_monthly' => round($computeMonthly + $diskMonthly, 2),
            'currency' => 'USD',
            'breakdown' => [
                ['item' => "{$size} (Compute Engine)", 'unit' => 'hours', 'unit_price' => $hourly, 'quantity' => $hours, 'subtotal' => round($computeMonthly, 2)],
                ['item' => "{$osDiskGb} GB pd-balanced", 'unit' => 'GB/month', 'unit_price' => 0.10, 'quantity' => $osDiskGb, 'subtotal' => round($diskMonthly, 2)],
            ],
            'price_type' => 'retail',
            'disclaimer' => 'GCP on-demand retail estimate. Actual costs depend on sustained use discounts, networking, and region.',
        ];
    }

    /**
     * Hardcoded AWS EC2 on-demand pricing (eu-west-2 base).
     *
     * @return array{total_monthly: float, currency: string, breakdown: array, price_type: string, disclaimer: string}
     */
    private function awsEstimate(string $region, string $size, int $osDiskGb, int $hours): array
    {
        $pricing = [
            't4g.nano' => 0.0042,
            't4g.micro' => 0.0084,
            't4g.small' => 0.0168,
            't4g.medium' => 0.0336,
            't3.nano' => 0.0052,
            't3.micro' => 0.0104,
            't3.small' => 0.0208,
        ];

        $hourly = $pricing[$size] ?? 0.01;
        $computeMonthly = $hourly * $hours;
        // EBS gp3: $0.08/GB/month
        $diskMonthly = $osDiskGb * 0.08;

        return [
            'total_monthly' => round($computeMonthly + $diskMonthly, 2),
            'currency' => 'USD',
            'breakdown' => [
                ['item' => "{$size} (EC2)", 'unit' => 'hours', 'unit_price' => $hourly, 'quantity' => $hours, 'subtotal' => round($computeMonthly, 2)],
                ['item' => "{$osDiskGb} GB gp3", 'unit' => 'GB/month', 'unit_price' => 0.08, 'quantity' => $osDiskGb, 'subtotal' => round($diskMonthly, 2)],
            ],
            'price_type' => 'retail',
            'disclaimer' => 'EC2 on-demand retail estimate. Actual costs depend on region, savings plans, and data transfer.',
        ];
    }
}
