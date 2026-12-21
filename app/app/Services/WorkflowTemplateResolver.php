<?php

namespace App\Services;

use RuntimeException;

class WorkflowTemplateResolver
{
    public function resolve(mixed $value, array $context): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item) => $this->resolve($item, $context), $value);
        }

        if (! is_string($value)) {
            return $value;
        }

        if (preg_match('/^\{\{\s*((?:inputs|blueprint|steps|platform)\.[a-zA-Z0-9_.-]+)\s*\}\}$/', $value, $match) === 1) {
            return $this->lookup($match[1], $context);
        }

        return preg_replace_callback(
            '/\{\{\s*((?:inputs|blueprint|steps|platform)\.[a-zA-Z0-9_.-]+)\s*\}\}/',
            function (array $match) use ($context): string {
                $resolved = $this->lookup($match[1], $context);
                if (! is_scalar($resolved) && $resolved !== null) {
                    throw new RuntimeException("Workflow reference '{$match[1]}' cannot be embedded as text.");
                }

                return (string) $resolved;
            },
            $value,
        );
    }

    private function lookup(string $reference, array $context): mixed
    {
        $path = str_starts_with($reference, 'blueprint.')
            ? 'inputs.'.substr($reference, strlen('blueprint.'))
            : $reference;
        $sentinel = new \stdClass;
        $resolved = data_get($context, $path, $sentinel);
        if ($resolved === $sentinel) {
            throw new RuntimeException("Workflow reference '{$reference}' is not available in this request snapshot.");
        }

        return $resolved;
    }
}
