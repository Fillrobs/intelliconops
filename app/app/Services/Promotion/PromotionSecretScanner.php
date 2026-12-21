<?php

namespace App\Services\Promotion;

final class PromotionSecretScanner
{
    private const REFERENCE = '/^vault:\/\/[A-Z][A-Z0-9_]{1,127}$/';

    /** @return array<int, array{path: string, reason: string}> */
    public function scan(mixed $value): array
    {
        $findings = [];
        $this->walk($value, '$', null, $findings);

        return $findings;
    }

    /** @return array<int, string> */
    public function vaultReferences(mixed $value): array
    {
        $references = [];
        $this->collectReferences($value, $references);

        return array_values(array_unique($references));
    }

    /** @param array<int, array{path: string, reason: string}> $findings */
    private function walk(mixed $value, string $path, ?string $key, array &$findings): void
    {
        if (is_array($value)) {
            foreach ($value as $childKey => $child) {
                $childKey = (string) $childKey;
                $this->walk($child, $path.'.'.$childKey, $childKey, $findings);
            }

            return;
        }

        if (! is_string($value)) {
            return;
        }

        if (preg_match(self::REFERENCE, $value) === 1) {
            return;
        }

        if (in_array($key, ['workflow_checksum', 'bundle_checksum', 'checksum'], true)) {
            return;
        }

        if ($key !== null && $this->sensitiveKey($key)) {
            $findings[] = ['path' => $path, 'reason' => "Sensitive field '{$key}' contains an inline value; use vault://NAME."];

            return;
        }

        foreach ($this->stringReasons($value) as $reason) {
            $findings[] = ['path' => $path, 'reason' => $reason];
        }
    }

    private function sensitiveKey(string $key): bool
    {
        if (in_array($key, ['secret_references', 'workflow_checksum', 'bundle_checksum', 'checksum'], true)) {
            return false;
        }

        return preg_match('/(?:password|passwd|token|secret|api[_-]?key|access[_-]?key|private[_-]?key|credential)/i', $key) === 1;
    }

    /** @return array<int, string> */
    private function stringReasons(string $value): array
    {
        $reasons = [];
        if (preg_match('/-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----/i', $value) === 1) {
            $reasons[] = 'Private key material is forbidden.';
        }
        if (preg_match('/\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/', $value) === 1) {
            $reasons[] = 'AWS access-key material is forbidden.';
        }
        if (preg_match('/(?:AccountKey|SharedAccessKey|client_secret|refresh_token|access_token)\s*[=:]\s*(?!["\']?\{\{)["\']?[^\s"\']{8,}/i', $value) === 1) {
            $reasons[] = 'Inline credential or connection-string material is forbidden.';
        }
        if (preg_match('/(?:X-Amz-Signature|[?&](?:sig|signature|token))=/i', $value) === 1) {
            $reasons[] = 'Signed URL or tokenized URL is forbidden.';
        }
        if (preg_match('/(?:^|\R)\s*(?:AWS_SECRET_ACCESS_KEY|AZURE_CLIENT_SECRET|GOOGLE_APPLICATION_CREDENTIALS|INTELLICONOPS_WORKER_TOKEN|APP_KEY)\s*=/mi', $value) === 1) {
            $reasons[] = 'Environment-variable secret material is forbidden.';
        }
        if (preg_match('/\b(?:password|passwd|token|secret|api[_-]?key|access[_-]?key|private[_-]?key|credential)\s*[=:]\s*(?!["\']?(?:\{\{|vault:\/\/|env:\/\/))["\']?[^\s,"\']{6,}/i', $value) === 1) {
            $reasons[] = 'Inline sensitive assignment is forbidden.';
        }
        if (preg_match_all('/(?<![A-Za-z0-9])([A-Za-z0-9+\/_=-]{40,})(?![A-Za-z0-9])/', $value, $matches)) {
            foreach ($matches[1] as $candidate) {
                if ($this->entropy($candidate) >= 4.5) {
                    $reasons[] = 'High-entropy opaque value is forbidden outside an approved reference field.';
                    break;
                }
            }
        }

        return array_values(array_unique($reasons));
    }

    private function entropy(string $value): float
    {
        $length = strlen($value);
        if ($length === 0) {
            return 0.0;
        }
        $frequencies = count_chars($value, 1);
        $entropy = 0.0;
        foreach ($frequencies as $count) {
            $probability = $count / $length;
            $entropy -= $probability * log($probability, 2);
        }

        return $entropy;
    }

    /** @param array<int, string> $references */
    private function collectReferences(mixed $value, array &$references): void
    {
        if (is_array($value)) {
            foreach ($value as $child) {
                $this->collectReferences($child, $references);
            }

            return;
        }

        if (! is_string($value)) {
            return;
        }

        if (preg_match_all('/\bvault:\/\/([A-Z][A-Z0-9_]{1,127})\b/', $value, $matches)) {
            array_push($references, ...$matches[1]);
        }
    }
}
