<?php

namespace App\Services\Knowledge\Policy;

final class AuditdPolicyValidator
{
    /** @return array{passed: bool, checks: array<string, bool>} */
    public function validate(array $workflow): array
    {
        $playbook = collect($workflow['steps'] ?? [])
            ->filter(fn (mixed $step): bool => is_array($step) && ($step['type'] ?? null) === 'ansible')
            ->map(fn (array $step): string => (string) ($step['config']['playbook'] ?? ''))
            ->implode("\n");
        $lower = mb_strtolower($playbook);
        $tasks = preg_split('/(?=^\s*-\s+name\s*:)/mi', $lower) ?: [];

        $checks = [
            'package_installed' => $this->hasTask($tasks, [
                '/ansible\.builtin\.(?:apt|package)\s*:/', '/name\s*:\s*["\']?auditd\b/', '/state\s*:\s*present/',
            ]),
            'service_enabled_and_started' => $this->hasTask($tasks, [
                '/ansible\.builtin\.(?:service|systemd(?:_service)?)\s*:/', '/name\s*:\s*["\']?auditd\b/',
                '/enabled\s*:\s*true/', '/state\s*:\s*started/',
            ]),
            'persistent_rules_file' => $this->hasTask($tasks, [
                '/ansible\.builtin\.(?:copy|template)\s*:/', '#/etc/audit/rules\.d/[^\s"\']+#',
            ]),
            'sudoers_rule' => str_contains($lower, '-w /etc/sudoers ')
                && str_contains($lower, '-p wa'),
            'sudoers_d_rule' => str_contains($lower, '-w /etc/sudoers.d/')
                && str_contains($lower, '-p wa'),
            'read_only_verification' => $this->hasTask($tasks, [
                '/auditctl\s+-l/', '/changed_when\s*:\s*false/',
            ]),
        ];

        return ['passed' => ! in_array(false, $checks, true), 'checks' => $checks];
    }

    /** @param array<int, string> $tasks @param array<int, string> $patterns */
    private function hasTask(array $tasks, array $patterns): bool
    {
        foreach ($tasks as $task) {
            if (collect($patterns)->every(fn (string $pattern): bool => preg_match($pattern, $task) === 1)) {
                return true;
            }
        }

        return false;
    }
}
