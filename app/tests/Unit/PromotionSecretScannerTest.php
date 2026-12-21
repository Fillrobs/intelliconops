<?php

namespace Tests\Unit;

use App\Services\Promotion\PromotionSecretScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PromotionSecretScannerTest extends TestCase
{
    #[DataProvider('forbiddenValues')]
    public function test_it_rejects_secret_like_values(string $value): void
    {
        $findings = app(PromotionSecretScanner::class)->scan(['description' => $value]);

        $this->assertNotEmpty($findings);
    }

    public static function forbiddenValues(): array
    {
        return [
            'private key' => ["-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----"],
            'aws key' => ['AKIAIOSFODNN7EXAMPLE'],
            'client secret' => ['client_secret=super-secret-value'],
            'signed URL' => ['https://example.test/file?X-Amz-Signature=abcdef'],
            'environment dump' => ["APP_KEY=base64:not-allowed-here\nAPP_ENV=production"],
            'high entropy value' => ['mJ7vQ2cL9xP4sN8kR6tW3yB5dF1hG0zA7uE2iO9pK4q'],
        ];
    }

    public function test_it_allows_vault_references_and_collects_only_the_names(): void
    {
        $value = [
            'secret_references' => [
                'database_password' => 'vault://DATABASE_PASSWORD',
            ],
        ];
        $scanner = app(PromotionSecretScanner::class);

        $this->assertSame([], $scanner->scan($value));
        $this->assertSame(['DATABASE_PASSWORD'], $scanner->vaultReferences($value));
    }
}
