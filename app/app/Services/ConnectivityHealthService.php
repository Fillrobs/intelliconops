<?php

namespace App\Services;

use App\Enums\ConnectivityMode;
use App\Models\CloudAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;

class ConnectivityHealthService
{
    public const HEALTHY_HANDSHAKE_SECONDS = 300;

    private ?array $wireGuardStatus = null;

    /** @return array<int, array<string, mixed>> */
    public function forAccounts(Collection $accounts): array
    {
        $requiresWireGuardCheck = $accounts->contains(fn (CloudAccount $account) => in_array(
            $account->connectivity_mode,
            [ConnectivityMode::DigitalOcean, ConnectivityMode::AwsVpc, ConnectivityMode::GcpVpc],
            true,
        ));
        $wireGuard = $requiresWireGuardCheck
            ? $this->wireGuardStatus()
            : ['available' => false, 'stdout' => '', 'error' => null];

        return $accounts->mapWithKeys(fn (CloudAccount $account) => [
            $account->id => $this->evaluate($account, $wireGuard),
        ])->all();
    }

    /** @return array<string, mixed> */
    public function forAccount(CloudAccount $account): array
    {
        return $this->forAccounts(collect([$account]))[$account->id];
    }

    /** @param array<int, array<string, mixed>>|null $statuses */
    public function forProvider(string $provider, Collection $accounts, ?array $statuses = null): array
    {
        if ($provider === 'mock') {
            return $this->result(
                true,
                'simulator',
                'Simulator ready',
                'The local simulator does not require private cloud connectivity.',
                'success',
            );
        }

        $providerAccounts = $accounts
            ->where('provider', $provider)
            ->where('enabled', true)
            ->values();
        if ($providerAccounts->isEmpty()) {
            return $this->result(
                false,
                'no_enabled_account',
                'No enabled cloud account',
                'Workflow execution requires an enabled '.strtoupper($provider).' cloud account.',
                'secondary',
            );
        }

        $statuses ??= $this->forAccounts($providerAccounts);
        $ready = $providerAccounts->first(
            fn (CloudAccount $account) => ($statuses[$account->id]['reachable'] ?? false) === true,
        );
        if ($ready) {
            return [
                ...$statuses[$ready->id],
                'label' => 'Automation path online',
            ];
        }

        $offline = $providerAccounts->first(
            fn (CloudAccount $account) => in_array(
                $statuses[$account->id]['code'] ?? null,
                ['tunnel_offline', 'worker_unavailable'],
                true,
            ),
        );
        if ($offline) {
            return [
                ...$statuses[$offline->id],
                'label' => 'Automation path offline',
            ];
        }

        $first = $providerAccounts->first();

        return [
            ...$statuses[$first->id],
            'label' => 'Automation path unavailable',
        ];
    }

    /** @param array{available: bool, stdout: string, error: string|null} $wireGuard */
    private function evaluate(CloudAccount $account, array $wireGuard): array
    {
        if ($account->provider === 'mock') {
            return $this->result(
                true,
                'simulator',
                'Simulator ready',
                'The local simulator does not require private cloud connectivity.',
                'success',
            );
        }
        if (! $account->enabled) {
            return $this->result(false, 'account_disabled', 'Account disabled', 'The cloud account is disabled.', 'secondary');
        }
        if (($account->connectivity_state['provisioned'] ?? false) !== true) {
            return $this->result(
                false,
                'not_provisioned',
                'Connectivity not provisioned',
                'Private connectivity has not been provisioned for this cloud account.',
                'warning',
            );
        }
        if ($account->connectivity_mode === ConnectivityMode::WslP2s) {
            return $this->result(
                true,
                'configured_not_tested',
                'Connectivity configured',
                'The P2S path is configured; live WireGuard handshake testing does not apply.',
                'info',
            );
        }
        if (! in_array($account->connectivity_mode, [
            ConnectivityMode::DigitalOcean,
            ConnectivityMode::AwsVpc,
            ConnectivityMode::GcpVpc,
        ], true)) {
            return $this->result(
                false,
                'not_configured',
                'Connectivity not configured',
                'This cloud account has no private automation connectivity mode.',
                'warning',
            );
        }

        $config = (string) ($account->connectivity_state['host_wg_config'] ?? '');
        if (! preg_match('#PublicKey\s*=\s*(\S+)#', $config, $keyMatch)) {
            return $this->result(
                false,
                'not_configured',
                'Tunnel not configured',
                'The worker has no captured WireGuard peer configuration for this account.',
                'warning',
            );
        }
        if (! $wireGuard['available']) {
            return $this->result(
                false,
                'worker_unavailable',
                'Connectivity test unavailable',
                $wireGuard['error'] ?? 'The automation worker could not report WireGuard status.',
                'danger',
            );
        }

        $peer = $this->peerStatus($wireGuard['stdout'], trim($keyMatch[1]));
        if (! $peer) {
            return $this->result(
                false,
                'tunnel_offline',
                'Tunnel offline',
                'The configured WireGuard peer is not active in the automation worker.',
                'danger',
            );
        }
        $healthy = $peer['handshake_seconds'] !== null
            && $peer['handshake_seconds'] < self::HEALTHY_HANDSHAKE_SECONDS;

        return [
            ...$this->result(
                $healthy,
                $healthy ? 'tunnel_online' : 'tunnel_offline',
                $healthy ? 'Tunnel online' : 'Tunnel offline',
                $healthy
                    ? "WireGuard handshake confirmed {$peer['handshake_seconds']} seconds ago."
                    : 'No recent WireGuard handshake was reported. Start the cloud router VM and wait for the tunnel to reconnect.',
                $healthy ? 'success' : 'danger',
            ),
            'active' => true,
            'handshake_seconds' => $peer['handshake_seconds'],
            'endpoint' => $peer['endpoint'],
            'interface' => $peer['interface'],
        ];
    }

    /** @return array{interface: string, handshake_seconds: int|null, endpoint: string|null}|null */
    private function peerStatus(string $output, string $expectedPeer): ?array
    {
        foreach (preg_split('/\n(?=interface:)/', trim($output)) ?: [] as $block) {
            if (! preg_match('/^interface:\s*(\S+)/m', $block, $interface)
                || ! preg_match('/^peer:\s*(\S+)/m', $block, $peer)
                || trim($peer[1]) !== $expectedPeer) {
                continue;
            }
            preg_match('/^endpoint:\s*(\S+)/m', $block, $endpoint);
            preg_match('/latest handshake:\s*(.+)$/m', $block, $handshake);

            return [
                'interface' => $interface[1],
                'handshake_seconds' => isset($handshake[1])
                    ? $this->durationSeconds(trim($handshake[1]))
                    : null,
                'endpoint' => $endpoint[1] ?? null,
            ];
        }

        return null;
    }

    private function durationSeconds(string $duration): ?int
    {
        if (! preg_match_all('/(\d+)\s*(second|minute|hour|day)s?/', $duration, $matches, PREG_SET_ORDER)) {
            return null;
        }

        return collect($matches)->sum(fn (array $match) => (int) $match[1] * match ($match[2]) {
            'day' => 86400,
            'hour' => 3600,
            'minute' => 60,
            default => 1,
        });
    }

    /** @return array<string, mixed> */
    private function result(
        bool $reachable,
        string $code,
        string $label,
        string $message,
        string $badge,
    ): array {
        return [
            'reachable' => $reachable,
            'code' => $code,
            'label' => $label,
            'message' => $message,
            'badge' => $badge,
            'active' => false,
            'handshake_seconds' => null,
            'endpoint' => null,
            'interface' => null,
            'checked_at' => now()->toISOString(),
        ];
    }

    /** @return array{available: bool, stdout: string, error: string|null} */
    private function wireGuardStatus(): array
    {
        if ($this->wireGuardStatus !== null) {
            return $this->wireGuardStatus;
        }

        try {
            $response = Http::withToken(config('services.intelliconops_worker.token'))
                ->acceptJson()
                ->timeout(5)
                ->get(config('services.intelliconops_worker.url').'/v1/wireguard/status');
            if ($response->successful() && $response->json('success')) {
                return $this->wireGuardStatus = [
                    'available' => true,
                    'stdout' => (string) $response->json('stdout'),
                    'error' => null,
                ];
            }

            return $this->wireGuardStatus = [
                'available' => false,
                'stdout' => '',
                'error' => 'The automation worker could not report WireGuard status.',
            ];
        } catch (\Throwable $exception) {
            report($exception);

            return $this->wireGuardStatus = [
                'available' => false,
                'stdout' => '',
                'error' => 'The connectivity test could not reach the automation worker.',
            ];
        }
    }
}
