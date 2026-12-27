<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class IacModuleSourceService
{
    public function __construct(private readonly IacModuleCatalog $catalogue) {}

    /** Return verified, bounded source bytes from the controlled worker image. */
    public function read(string $key, string $version, ?string $expected = null): array
    {
        if (! $this->catalogue->find($key, $version)) {
            throw new RuntimeException('The OpenTofu module is not in the controlled catalogue.');
        }
        try {
            $response = Http::withToken(config('services.intelliconops_worker.token'))->acceptJson()->timeout(10)
                ->get(config('services.intelliconops_worker.url').'/v1/iac/module-source', ['module_key' => $key, 'module_version' => $version]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('The controlled OpenTofu module source is unavailable from the worker.', previous: $exception);
        }
        if ($response->failed()) {
            throw new RuntimeException('The controlled OpenTofu module source is unavailable from the worker.');
        }
        $source = $response->json();
        $files = $source['files'] ?? null;
        if (($source['module_key'] ?? null) !== $key || ($source['module_version'] ?? null) !== $version
            || ($source['algorithm'] ?? null) !== 'sha256-path-file-v1' || ! is_array($files) || $files === [] || count($files) > 64) {
            throw new RuntimeException('The worker returned an invalid OpenTofu source manifest.');
        }
        $verified = [];
        $bytes = 0;
        foreach ($files as $file) {
            if (! is_array($file)) {
                throw new RuntimeException('The worker returned an invalid OpenTofu source file.');
            }
            $path = $file['path'] ?? null;
            $content = $file['content'] ?? null;
            if (! is_string($path) || ! preg_match('~^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$~D', $path)
                || array_intersect(explode('/', $path), ['.', '..']) !== []
                || (! str_ends_with($path, '.tf') && ! str_ends_with($path, '.tf.json') && basename($path) !== '.terraform.lock.hcl')
                || isset($verified[$path]) || ! is_string($content) || ! mb_check_encoding($content, 'UTF-8')
                || ($file['sha256'] ?? null) !== hash('sha256', $content)) {
                throw new RuntimeException('The worker returned an invalid OpenTofu source file.');
            }
            $bytes += strlen($content);
            if ($bytes > 512 * 1024) {
                throw new RuntimeException('The OpenTofu module source exceeds the permitted size.');
            }
            $verified[$path] = ['path' => $path, 'sha256' => $file['sha256'], 'content' => $content];
        }
        ksort($verified, SORT_STRING);
        $manifest = '';
        foreach ($verified as $file) {
            $manifest .= $file['path']."\0".$file['sha256']."\n";
        }
        $checksum = hash('sha256', $manifest);
        if ($checksum !== ($source['checksum'] ?? null)) {
            throw new RuntimeException('The OpenTofu source manifest checksum is invalid.');
        }
        if ($expected !== null && ! hash_equals($expected, $checksum)) {
            throw new RuntimeException('The reviewed module bytes are unavailable. The worker contains a different source checksum.');
        }

        return ['module_key' => $key, 'module_version' => $version, 'algorithm' => 'sha256-path-file-v1', 'checksum' => $checksum, 'files' => array_values($verified)];
    }

    /** Validate every reviewed module without storing or executing its source files. */
    public function verifySpec(array $spec): array
    {
        $checks = [];
        foreach (self::moduleSteps($spec) as $step) {
            $config = $step['config'];
            $this->catalogue->validateSelection($config['module_key'], $config['module_version'], $spec['provider']);
            $checksum = $config['module_source_checksum'] ?? null;
            if (! self::validChecksum($checksum)) {
                throw new RuntimeException('OpenTofu module source is not pinned. Pin the worker source in this draft, or confirm a version migration before continuing with validation and review.');
            }
            $manifest = $this->read($config['module_key'], $config['module_version'], $checksum);
            $checks[] = ['key' => 'module_source_'.$step['key'], 'name' => 'OpenTofu module source', 'status' => 'pass',
                'message' => $manifest['module_key'].' v'.$manifest['module_version'].' · verified SHA-256 '.$checksum];
        }

        return $checks;
    }

    public static function hasPins(array $spec): bool
    {
        foreach (self::moduleSteps($spec) as $step) {
            if (! self::validChecksum($step['config']['module_source_checksum'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    public static function validChecksum(mixed $checksum): bool
    {
        return is_string($checksum) && preg_match('/^[a-f0-9]{64}$/D', $checksum) === 1;
    }

    public static function moduleSteps(array $spec): array
    {
        $steps = $spec['workflow_definition']['steps'] ?? [];
        foreach ($spec['maintenance_actions'] ?? [] as $action) {
            $steps = [...$steps, ...($action['workflow_definition']['steps'] ?? [])];
        }

        return array_values(array_filter($steps, fn ($step) => ($step['type'] ?? null) === 'opentofu'));
    }
}
