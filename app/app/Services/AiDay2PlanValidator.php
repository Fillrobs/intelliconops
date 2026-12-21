<?php

namespace App\Services;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * Validates the semantic plan before any source is generated or executed.
 * The LLM is deliberately not trusted to choose modules or arbitrary commands.
 */
class AiDay2PlanValidator
{
    private const ACTION_ENGINES = [
        'install_package' => 'ansible',
        'remove_package' => 'ansible',
        'service_control' => 'ansible',
        'create_file' => 'ansible',
        'create_directory' => 'ansible',
        'line_in_file' => 'ansible',
        'apt_upgrade' => 'ansible',
        'restart_failed_services' => 'ansible',
        'diagnostic_bundle' => 'ansible',
        'diagnostic_command' => 'ansible',
        'shell_command' => 'ansible', // legacy plans are normalised to diagnostic_command
        'collect_vm_stats' => 'ansible',
        'docker_container' => 'ansible',
        'network_security_change' => 'opentofu',
    ];

    private const VERIFICATION_TYPES = ['service', 'http', 'port', 'file', 'artifact', 'package', 'command'];

    /**
     * Supported Day-2 actions and the engine that executes each, without legacy aliases.
     *
     * @return array<string, string>
     */
    public static function actionEngines(): array
    {
        return array_diff_key(self::ACTION_ENGINES, ['shell_command' => true]);
    }

    /** @return array<string, mixed> */
    public function validate(array $plan, array $vmContext): array
    {
        $summary = $plan['summary'] ?? null;
        $operations = $plan['operations'] ?? null;
        $verification = $plan['verification'] ?? null;

        if (! is_string($summary) || trim($summary) === '' || mb_strlen($summary) > 1000) {
            throw new RuntimeException('The Day-2 plan requires a non-empty summary of at most 1,000 characters.');
        }
        if (! is_array($operations) || $operations === [] || count($operations) > 30) {
            throw new RuntimeException('The Day-2 plan must contain between 1 and 30 operations.');
        }
        if (! is_array($verification) || count($verification) > 20) {
            throw new RuntimeException('The Day-2 plan verification field must be an array with at most 20 checks.');
        }

        $normalisedOperations = [];
        foreach (array_values($operations) as $index => $operation) {
            if (! is_array($operation)) {
                throw new RuntimeException("Day-2 operation {$index} must be an object.");
            }
            $action = $operation['action'] ?? null;
            $engine = $operation['engine'] ?? null;
            $description = $operation['description'] ?? null;
            if (! is_string($action) || ! isset(self::ACTION_ENGINES[$action])) {
                throw new RuntimeException("Day-2 operation {$index} uses an unsupported action.");
            }
            if ($engine !== self::ACTION_ENGINES[$action]) {
                throw new RuntimeException("Day-2 operation {$index} uses the wrong execution engine for {$action}.");
            }
            if (! is_string($description) || trim($description) === '' || mb_strlen($description) > 300 || preg_match('/[\r\n\x00-\x08\x0b\x0c\x0e-\x1f]/', $description)) {
                throw new RuntimeException("Day-2 operation {$index} has an invalid description.");
            }

            $normalisedAction = $action === 'shell_command' ? 'diagnostic_command' : $action;
            $normalisedOperations[] = [
                'engine' => $engine,
                'action' => $normalisedAction,
                'description' => trim($description),
                'spec' => $this->validateOperationSpec($normalisedAction, $operation['spec'] ?? [], $vmContext),
            ];
        }

        $artifactFilenames = collect($normalisedOperations)
            ->where('action', 'collect_vm_stats')
            ->pluck('spec.filename')
            ->filter()
            ->all();
        $normalisedVerification = [];
        foreach (array_values($verification) as $index => $check) {
            if (is_array($check) && ($check['type'] ?? null) === 'file') {
                $legacyPath = $check['spec']['path'] ?? null;
                if (is_string($legacyPath) && in_array(basename($legacyPath), $artifactFilenames, true)) {
                    $check['type'] = 'artifact';
                    $check['spec'] = ['filename' => basename($legacyPath)];
                }
            }
            if (! is_array($check) || ! in_array($check['type'] ?? null, self::VERIFICATION_TYPES, true)) {
                throw new RuntimeException("Day-2 verification {$index} uses an unsupported type.");
            }
            $description = $check['description'] ?? null;
            if (! is_string($description) || trim($description) === '' || mb_strlen($description) > 300) {
                throw new RuntimeException("Day-2 verification {$index} requires a valid description.");
            }
            $normalisedVerification[] = [
                'type' => $check['type'],
                'description' => trim($description),
                'spec' => $this->validateVerificationSpec($check['type'], $check['spec'] ?? [], $vmContext),
            ];
        }

        $risk = $this->riskFor($normalisedOperations);

        return [
            'summary' => trim($summary),
            'risk_level' => $risk,
            'requires_approval' => true,
            'mode' => collect($normalisedOperations)->every(fn (array $operation) => str_starts_with($operation['action'], 'diagnostic_') || $operation['action'] === 'collect_vm_stats')
                ? 'diagnostic' : 'change',
            'operations' => $normalisedOperations,
            'verification' => $normalisedVerification,
        ];
    }

    /** @return array<string, mixed> */
    private function validateOperationSpec(string $action, mixed $spec, array $vmContext): array
    {
        if (! is_array($spec)) {
            throw new RuntimeException("The {$action} specification must be an object.");
        }

        return match ($action) {
            'install_package', 'remove_package' => [
                'name' => $this->safeName($spec['name'] ?? null, 'package'),
                'state' => $action === 'remove_package' ? 'absent' : 'present',
            ],
            'service_control' => [
                'name' => $this->safeName($spec['name'] ?? null, 'service'),
                'state' => $this->oneOf($spec['state'] ?? null, ['started', 'stopped', 'restarted'], 'service state'),
                'enabled' => (bool) ($spec['enabled'] ?? false),
            ],
            'create_file' => [
                'path' => $this->safePath($spec['path'] ?? null),
                'content' => $this->boundedString($spec['content'] ?? null, 'file content', 100000, true),
                'owner' => $this->safeName($spec['owner'] ?? 'root', 'owner'),
                'group' => $this->safeName($spec['group'] ?? 'root', 'group'),
                'mode' => $this->mode($spec['mode'] ?? '0644'),
                'backup' => true,
            ],
            'create_directory' => [
                'path' => $this->safePath($spec['path'] ?? null),
                'owner' => $this->safeName($spec['owner'] ?? 'root', 'owner'),
                'group' => $this->safeName($spec['group'] ?? 'root', 'group'),
                'mode' => $this->mode($spec['mode'] ?? '0755'),
            ],
            'line_in_file' => [
                'path' => $this->safePath($spec['path'] ?? null),
                'line' => $this->boundedString($spec['line'] ?? null, 'configuration line', 4000, true),
                'regexp' => $this->boundedString($spec['regexp'] ?? null, 'configuration regular expression', 1000),
                'backup' => true,
            ],
            'apt_upgrade' => [
                'upgrade' => $this->oneOf($spec['upgrade'] ?? 'safe', ['safe', 'full', 'dist'], 'APT upgrade mode'),
                'autoremove' => (bool) ($spec['autoremove'] ?? false),
            ],
            'restart_failed_services', 'diagnostic_bundle' => [],
            'diagnostic_command' => ['argv' => $this->diagnosticArgv($spec)],
            'collect_vm_stats' => [
                'filename' => $this->safeJsonFilename($spec['filename'] ?? (isset($spec['path']) ? basename((string) $spec['path']) : 'vm_stats.json')),
            ],
            'docker_container' => [
                'name' => $this->safeName($spec['name'] ?? null, 'container'),
                'image' => $this->dockerImage($spec['image'] ?? null),
                'state' => $this->oneOf($spec['state'] ?? 'started', ['started', 'stopped', 'absent'], 'container state'),
                'published_ports' => $this->ports($spec['published_ports'] ?? []),
                'restart_policy' => $this->oneOf($spec['restart_policy'] ?? 'unless-stopped', ['no', 'always', 'on-failure', 'unless-stopped'], 'container restart policy'),
            ],
            'network_security_change' => [
                'direction' => 'ingress',
                'protocol' => $this->oneOf(strtolower((string) ($spec['protocol'] ?? 'tcp')), ['tcp', 'udp'], 'network protocol'),
                'port' => $this->port($spec['port'] ?? null),
                'source_cidrs' => $this->cidrs($spec['source_cidrs'] ?? []),
                'security_group_ids' => array_values(array_filter($vmContext['existing_network']['security_group_ids'] ?? [], 'is_string')),
            ],
        };
    }

    /** @return array<string, mixed> */
    private function validateVerificationSpec(string $type, mixed $spec, array $vmContext): array
    {
        if (! is_array($spec)) {
            throw new RuntimeException("The {$type} verification specification must be an object.");
        }

        return match ($type) {
            'service' => [
                'name' => $this->safeName($spec['name'] ?? null, 'service'),
                'expected' => $this->oneOf($spec['expected'] ?? 'running', ['running', 'stopped'], 'expected service state'),
            ],
            'http' => [
                'host' => $this->verificationHost($spec['host'] ?? 'VM_PRIVATE_IP', $vmContext),
                'port' => $this->port($spec['port'] ?? 80),
                'path' => $this->httpPath($spec['path'] ?? '/'),
                'expected_status' => $this->httpStatus($spec['expected_status'] ?? 200),
                'expected_content' => isset($spec['expected_content']) ? $this->boundedString($spec['expected_content'], 'expected HTTP content', 4000, true) : null,
            ],
            'port' => [
                'port' => $this->port($spec['port'] ?? null),
                'expected' => $this->oneOf($spec['expected'] ?? 'listening', ['listening', 'closed'], 'expected port state'),
            ],
            'file' => [
                'path' => $this->safePath($spec['path'] ?? null),
                'checksum' => isset($spec['checksum']) ? $this->checksum($spec['checksum']) : null,
            ],
            'artifact' => [
                'filename' => $this->safeJsonFilename($spec['filename'] ?? null),
                'kind' => 'vm_facts',
            ],
            'package' => [
                'name' => $this->safeName($spec['name'] ?? null, 'package'),
                'expected' => $this->oneOf($spec['expected'] ?? 'installed', ['installed', 'absent'], 'expected package state'),
            ],
            'command' => [
                'argv' => $this->diagnosticArgv($spec),
                'expected_output' => isset($spec['expected_output']) ? $this->boundedString($spec['expected_output'], 'expected command output', 2000, true) : null,
            ],
        };
    }

    private function riskFor(array $operations): string
    {
        $risk = 'low';
        foreach ($operations as $operation) {
            $action = $operation['action'];
            if (in_array($action, ['remove_package', 'apt_upgrade', 'restart_failed_services', 'line_in_file', 'docker_container', 'network_security_change'], true)) {
                $risk = 'medium';
            }
            if ($action === 'network_security_change'
                && in_array('0.0.0.0/0', $operation['spec']['source_cidrs'], true)
                && in_array($operation['spec']['port'], [22, 3389], true)) {
                return 'high';
            }
        }

        return $risk;
    }

    private function diagnosticArgv(array $spec): array
    {
        $argv = $spec['argv'] ?? null;
        if (! is_array($argv) && is_string($spec['shell'] ?? null)) {
            $shell = trim($spec['shell']);
            if (preg_match('/[;&|><`$(){}\[\]\\\r\n]/', $shell)) {
                throw new RuntimeException('Diagnostic commands cannot contain shell operators or substitutions.');
            }
            $argv = str_getcsv($shell, ' ', '"', '\\');
        }
        if (! is_array($argv) || $argv === [] || count($argv) > 12) {
            throw new RuntimeException('A diagnostic command requires an argv array of at most 12 values.');
        }
        $argv = array_values(array_map(fn ($value) => $this->boundedString($value, 'diagnostic argument', 255), $argv));
        $binary = basename($argv[0]);
        $arguments = array_slice($argv, 1);
        $approved = match ($binary) {
            'df' => count($arguments) === 1 && in_array($arguments[0], ['-h', '-i'], true),
            'free' => count($arguments) === 1 && in_array($arguments[0], ['-m', '-h'], true),
            'uptime' => $arguments === [],
            'vmstat' => $arguments === ['1', '5'],
            'iostat' => $arguments === ['-xz', '1', '3'],
            'ss' => count($arguments) === 1 && in_array($arguments[0], ['-tulpen', '-s'], true),
            'ps' => $arguments === ['aux'] || (count($arguments) === 2 && $arguments[0] === '-eo' && preg_match('/^[a-zA-Z0-9_,%:-]+$/', $arguments[1])),
            'systemctl' => $arguments === ['--failed', '--no-pager'] || $arguments === ['--failed', '--no-pager', 'list-units']
                || (count($arguments) === 2 && $arguments[0] === 'is-active' && preg_match('/^[a-zA-Z0-9_.@-]+$/', $arguments[1])),
            'journalctl' => count($arguments) === 5 && array_slice($arguments, 0, 4) === ['--no-pager', '-p', 'warning', '-n']
                && ctype_digit($arguments[4]) && (int) $arguments[4] <= 500,
            'test' => count($arguments) === 2 && in_array($arguments[0], ['-e', '-f', '-d'], true)
                && $this->isSafeInspectionPath($arguments[1]),
            default => false,
        };
        if (! $approved) {
            throw new RuntimeException("Diagnostic binary '{$binary}' is not approved.");
        }

        return $argv;
    }

    private function safeName(mixed $value, string $label): string
    {
        $value = $this->boundedString($value, $label, 128);
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.@+:-]*$/', $value)) {
            throw new RuntimeException("The {$label} name contains unsupported characters.");
        }

        return $value;
    }

    private function safePath(mixed $value): string
    {
        $path = $this->boundedString($value, 'path', 4096);
        if (! str_starts_with($path, '/') || str_contains($path, '..') || preg_match('/[\r\n\x00]/', $path)) {
            throw new RuntimeException('Managed paths must be absolute and cannot contain traversal or control characters.');
        }
        foreach (['/etc/shadow', '/etc/gshadow', '/root/.ssh', '/proc/', '/sys/', '/dev/'] as $blocked) {
            if ($path === rtrim($blocked, '/') || str_starts_with($path, $blocked)) {
                throw new RuntimeException("The managed path '{$path}' is protected by policy.");
            }
        }

        return $path;
    }

    private function safeJsonFilename(mixed $value): string
    {
        $filename = $this->boundedString($value, 'artifact filename', 128);
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,119}\.json$/', $filename)) {
            throw new RuntimeException('Artifact filenames must be simple JSON filenames without paths or additional extensions.');
        }

        return $filename;
    }

    private function isSafeInspectionPath(mixed $value): bool
    {
        try {
            $this->safePath($value);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    private function verificationHost(mixed $value, array $context): string
    {
        $host = $this->boundedString($value, 'verification host', 255);
        $allowed = array_filter(['VM_PRIVATE_IP', 'VM_PUBLIC_IP', $context['private_ip'] ?? null, $context['public_ip'] ?? null]);
        if (! in_array($host, $allowed, true)) {
            throw new RuntimeException('HTTP verification may only target the selected VM.');
        }

        return $host;
    }

    private function httpPath(mixed $value): string
    {
        $path = $this->boundedString($value, 'HTTP path', 2048);
        if (! str_starts_with($path, '/') || str_contains($path, "\n")) {
            throw new RuntimeException('HTTP verification paths must begin with /.');
        }

        return $path;
    }

    private function dockerImage(mixed $value): string
    {
        $image = $this->boundedString($value, 'container image', 255);
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._\/-]*(?::[a-zA-Z0-9._-]+)?(?:@sha256:[a-f0-9]{64})?$/', $image)) {
            throw new RuntimeException('The container image reference is invalid.');
        }

        return $image;
    }

    private function ports(mixed $ports): array
    {
        if (! is_array($ports) || count($ports) > 20) {
            throw new RuntimeException('Container published_ports must be an array of at most 20 host:container mappings.');
        }
        foreach ($ports as $mapping) {
            if (! is_string($mapping) || ! preg_match('/^(\d{1,5}):(\d{1,5})$/', $mapping, $match)) {
                throw new RuntimeException('Container ports must use host:container format.');
            }
            $this->port((int) $match[1]);
            $this->port((int) $match[2]);
        }

        return array_values($ports);
    }

    private function cidrs(mixed $cidrs): array
    {
        if (! is_array($cidrs) || $cidrs === [] || count($cidrs) > 20) {
            throw new RuntimeException('Network changes require between 1 and 20 source CIDRs.');
        }
        foreach ($cidrs as $cidr) {
            if (! is_string($cidr) || ! preg_match('/^([0-9a-f:.]+)\/(\d{1,3})$/i', $cidr, $match)
                || filter_var($match[1], FILTER_VALIDATE_IP) === false) {
                throw new RuntimeException("Invalid source CIDR '{$cidr}'.");
            }
            $max = str_contains($match[1], ':') ? 128 : 32;
            if ((int) $match[2] > $max) {
                throw new RuntimeException("Invalid source CIDR '{$cidr}'.");
            }
        }

        return array_values(array_unique($cidrs));
    }

    private function port(mixed $value): int
    {
        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) {
            throw new RuntimeException('Ports must be integers between 1 and 65535.');
        }

        return (int) $value;
    }

    private function httpStatus(mixed $value): int
    {
        if (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 100, 'max_range' => 599]]) === false) {
            throw new RuntimeException('Expected HTTP status must be between 100 and 599.');
        }

        return (int) $value;
    }

    private function mode(mixed $value): string
    {
        $mode = (string) $value;
        if (! preg_match('/^0[0-7]{3}$/', $mode)) {
            throw new RuntimeException('File modes must use four-digit octal notation.');
        }

        return $mode;
    }

    private function checksum(mixed $value): string
    {
        $checksum = $this->boundedString($value, 'checksum', 80);
        if (! preg_match('/^(sha256:)?[a-f0-9]{64}$/', $checksum)) {
            throw new RuntimeException('File checksum must be a SHA-256 digest.');
        }

        return Str::after($checksum, 'sha256:');
    }

    private function oneOf(mixed $value, array $allowed, string $label): string
    {
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            throw new RuntimeException("The {$label} is unsupported.");
        }

        return $value;
    }

    private function boundedString(mixed $value, string $label, int $max, bool $allowEmpty = false): string
    {
        if (! is_string($value) || (! $allowEmpty && trim($value) === '') || mb_strlen($value) > $max || str_contains($value, "\0")) {
            throw new RuntimeException("The {$label} is invalid or exceeds {$max} characters.");
        }

        return $value;
    }
}
