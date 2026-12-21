<?php

namespace App\Services;

use App\Models\AiDay2Operation;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Process\Process;

class AiDay2ArtifactRepository
{
    public function __construct(private Filesystem $files) {}

    /** @return array{path: string, commit: string}|null */
    public function persist(AiDay2Operation $operation): ?array
    {
        $root = trim((string) config('services.ai_day2.git_repository'));
        if ($root === '') {
            return null;
        }

        $realRoot = realpath($root);
        if ($realRoot === false || ! is_dir($realRoot.'/.git')) {
            throw new RuntimeException('AI Day-2 artifact repository must be an existing Git working tree.');
        }

        $relative = 'operations/'.preg_replace('/[^a-zA-Z0-9_-]/', '_', $operation->id);
        $directory = $realRoot.'/'.$relative;
        $this->files->ensureDirectoryExists($directory, 0750, true);
        $this->files->put($directory.'/plan.json', json_encode($operation->plan_json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        $this->files->put($directory.'/playbook.yml', rtrim((string) $operation->generated_ansible)."\n");
        if (filled($operation->generated_rollback)) {
            $this->files->put($directory.'/rollback.yml', rtrim($operation->generated_rollback)."\n");
        }
        if (filled($operation->generated_opentofu)) {
            $this->files->put($directory.'/opentofu-intent.txt', rtrim($operation->generated_opentofu)."\n");
        }
        if (filled($operation->generated_python)) {
            $this->files->put($directory.'/verification.py', rtrim($operation->generated_python)."\n");
        }
        $this->files->put($directory.'/metadata.json', json_encode([
            'operation_id' => $operation->id,
            'series_id' => $operation->series_id,
            'revision' => $operation->revision,
            'vm_id' => $operation->vm_id,
            'requested_by' => $operation->user_id,
            'summary' => $operation->ai_summary,
            'risk_level' => $operation->risk_level,
            'content_checksum' => $operation->content_checksum,
            'validated_at' => $operation->validated_at?->toIso8601String(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

        $this->git($realRoot, ['add', '--', $relative]);
        $status = $this->git($realRoot, ['status', '--porcelain', '--', $relative]);
        if (trim($status) !== '') {
            $this->git($realRoot, [
                '-c', 'user.name=IntelliconOps',
                '-c', 'user.email=intelliconops@localhost',
                'commit', '-m', "AI Day-2 {$operation->id} revision {$operation->revision}", '--', $relative,
            ]);
        }
        $commit = trim($this->git($realRoot, ['rev-parse', 'HEAD']));

        return ['path' => $relative, 'commit' => $commit];
    }

    private function git(string $root, array $arguments): string
    {
        $process = new Process(['git', '-C', $root, ...$arguments]);
        $process->setTimeout(30);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('Could not persist Day-2 artifacts in Git: '.trim($process->getErrorOutput() ?: $process->getOutput()));
        }

        return $process->getOutput();
    }
}
