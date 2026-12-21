<?php

namespace App\Services;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Http;

/**
 * Sends signed outbound webhooks.
 *
 * Each webhook payload is signed with HMAC-SHA256 using a per-webhook
 * secret. The signature is sent in the X-IntelliconOps-Signature header.
 */
class WebhookService
{
    private const TIMEOUT = 10;         // seconds

    private const MAX_RETRIES = 2;

    private const RETRY_DELAY_MS = 1000;

    /**
     * Fire webhooks for a given event.
     */
    public function dispatch(string $event, array $payload): void
    {
        $webhooks = Webhook::where('active', true)
            ->whereJsonContains('events', $event)
            ->get();

        foreach ($webhooks as $webhook) {
            $this->deliver($webhook, $event, $payload);
        }
    }

    protected function deliver(Webhook $webhook, string $event, array $payload): void
    {
        $envelope = [
            'event' => $event,
            'timestamp' => now()->toIso8601String(),
            'id' => (string) str()->ulid(),
            'data' => $payload,
        ];

        $body = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $signature = $this->sign($body, $webhook->secret);

        for ($attempt = 1; $attempt <= self::MAX_RETRIES + 1; $attempt++) {
            try {
                $response = Http::timeout(self::TIMEOUT)
                    ->withHeaders([
                        'Content-Type' => 'application/json',
                        'X-IntelliconOps-Signature' => $signature,
                        'X-IntelliconOps-Event' => $event,
                        'X-IntelliconOps-Delivery-Id' => $envelope['id'],
                    ])
                    ->post($webhook->url, $envelope);

                WebhookDelivery::create([
                    'webhook_id' => $webhook->id,
                    'event' => $event,
                    'payload' => $envelope,
                    'response_code' => $response->status(),
                    'response_body' => mb_substr($response->body(), 0, 2000),
                    'attempt' => $attempt,
                    'status' => $response->successful() ? 'delivered' : 'failed',
                    'error' => $response->successful() ? null : "HTTP {$response->status()}",
                    'delivered_at' => $response->successful() ? now() : null,
                ]);

                if ($response->successful()) {
                    return;
                }

                // Retry on server errors (5xx)
                if ($response->serverError() && $attempt <= self::MAX_RETRIES) {
                    usleep(self::RETRY_DELAY_MS * 1000 * $attempt);

                    continue;
                }

                return;
            } catch (\Throwable $e) {
                WebhookDelivery::create([
                    'webhook_id' => $webhook->id,
                    'event' => $event,
                    'payload' => $envelope,
                    'response_code' => null,
                    'attempt' => $attempt,
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ]);

                if ($attempt <= self::MAX_RETRIES) {
                    usleep(self::RETRY_DELAY_MS * 1000 * $attempt);

                    continue;
                }
            }
        }
    }

    /**
     * Create an HMAC-SHA256 signature.
     */
    public function sign(string $body, string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $secret);
    }

    /**
     * Verify a signature (for inbound use / testing).
     */
    public function verify(string $body, string $secret, string $signature): bool
    {
        $expected = $this->sign($body, $secret);

        return hash_equals($expected, $signature);
    }
}
