<?php

namespace App\Services\Promotion;

use RuntimeException;

final class PromotionSigner
{
    public function __construct(private readonly CanonicalJson $json) {}

    /**
     * @param  array<string, mixed>  $artifact
     * @return array{algorithm: string, key_fingerprint: string, value: string}|null
     */
    public function sign(array $artifact): ?array
    {
        $secret = $this->secretKey();
        if ($secret === null) {
            return null;
        }

        $public = sodium_crypto_sign_publickey_from_secretkey($secret);
        $signature = sodium_crypto_sign_detached($this->json->encode($artifact), $secret);

        return [
            'algorithm' => 'Ed25519',
            'key_fingerprint' => hash('sha256', $public),
            'value' => base64_encode($signature),
        ];
    }

    /** @param array<string, mixed> $artifact */
    public function verify(array $artifact): void
    {
        $signature = $artifact['signature'] ?? null;
        $required = (bool) config('promotion.require_signature', false);
        if (! is_array($signature)) {
            if ($required) {
                throw new RuntimeException('A trusted Ed25519 promotion signature is required.');
            }

            return;
        }

        if (array_diff(array_keys($signature), ['algorithm', 'key_fingerprint', 'value']) !== []
            || array_diff(['algorithm', 'key_fingerprint', 'value'], array_keys($signature)) !== []) {
            throw new RuntimeException('Promotion signature has missing or unexpected properties.');
        }
        if (($signature['algorithm'] ?? null) !== 'Ed25519'
            || ! is_string($signature['key_fingerprint'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/', $signature['key_fingerprint']) !== 1
            || ! is_string($signature['value'] ?? null)) {
            throw new RuntimeException('Promotion signature metadata is invalid.');
        }

        $public = $this->publicKey();
        if ($public === null) {
            throw new RuntimeException('A promotion signature is present but no trusted public key is configured.');
        }
        if (! hash_equals(hash('sha256', $public), $signature['key_fingerprint'])) {
            throw new RuntimeException('Promotion signature key fingerprint is not trusted.');
        }

        $raw = base64_decode($signature['value'], true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Promotion signature value is invalid.');
        }

        unset($artifact['signature']);
        if (! sodium_crypto_sign_verify_detached($raw, $this->json->encode($artifact), $public)) {
            throw new RuntimeException('Promotion signature verification failed.');
        }
    }

    /** @return non-empty-string|null */
    private function secretKey(): ?string
    {
        $encoded = config('promotion.signing_private_key');
        if (! is_string($encoded) || trim($encoded) === '') {
            return null;
        }
        $raw = base64_decode($encoded, true);
        if ($raw === false) {
            throw new RuntimeException('PROMOTION_SIGNING_PRIVATE_KEY is not valid base64.');
        }
        if (strlen($raw) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($raw));
        }
        if (strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('PROMOTION_SIGNING_PRIVATE_KEY must contain a 32-byte seed or 64-byte Ed25519 secret key.');
        }

        return $raw;
    }

    /** @return non-empty-string|null */
    private function publicKey(): ?string
    {
        $encoded = config('promotion.signing_public_key');
        if (is_string($encoded) && trim($encoded) !== '') {
            $raw = base64_decode($encoded, true);
            if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new RuntimeException('PROMOTION_SIGNING_PUBLIC_KEY must contain a base64-encoded 32-byte Ed25519 public key.');
            }

            return $raw;
        }

        $secret = $this->secretKey();

        return $secret === null ? null : sodium_crypto_sign_publickey_from_secretkey($secret);
    }
}
