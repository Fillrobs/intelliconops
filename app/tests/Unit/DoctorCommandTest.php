<?php

namespace Tests\Unit;

use App\Console\Commands\Doctor;
use Tests\TestCase;

class DoctorCommandTest extends TestCase
{
    public function test_disk_space_check_handles_a_missing_storage_directory(): void
    {
        $missingBackupPath = storage_path('app/backups');
        if (is_dir($missingBackupPath)) {
            rmdir($missingBackupPath);
        }

        $command = new Doctor;
        $method = new \ReflectionMethod($command, 'checkDiskSpace');
        $method->invoke($command);

        $results = new \ReflectionProperty($command, 'results');
        $checks = $results->getValue($command);

        $this->assertStringContainsString('Disk space', $checks[0][0]);
        $this->assertNotSame('No such file or directory', $checks[0][2]);
    }
}
