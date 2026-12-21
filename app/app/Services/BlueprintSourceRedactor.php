<?php

namespace App\Services;

class BlueprintSourceRedactor
{
    public function redact(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && preg_match('/password|passwd|token|private.?key|credential/i', $key) === 1) {
            if (is_string($value) && preg_match('/^(vault|env):\/\//', $value) === 1) {
                return $value;
            }

            return '[REDACTED]';
        }
        if (! is_array($value)) {
            return $value;
        }

        $redacted = [];
        foreach ($value as $childKey => $child) {
            $redacted[$childKey] = $this->redact($child, (string) $childKey);
        }

        return $redacted;
    }
}
