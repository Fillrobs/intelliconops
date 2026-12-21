<?php

namespace App\Console\Commands;

use App\Models\CloudAccount;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;

class CredentialsExport extends Command
{
    protected $signature = 'credentials:export
                            {--file= : Output bundle path (default: storage/app/credentials-export.json)}
                            {--passphrase-file= : File whose first line is the transport passphrase}
                            {--iterations=200000 : PBKDF2 iterations for key derivation}';

    protected $description = 'Export cloud-account credentials to an encrypted transport bundle (re-encrypted from APP_KEY to a passphrase key)';

    public function handle(): int
    {
        $path = $this->option('file') ?: storage_path('app/credentials-export.json');
        $passphrase = $this->resolvePassphrase();
        if ($passphrase === null) {
            return self::FAILURE;
        }

        $accounts = CloudAccount::all()->map(fn (CloudAccount $a) => [
            'provider' => $a->provider,
            'name' => $a->name,
            'tenant_id' => $a->tenant_id,
            'subscription_id' => $a->subscription_id,
            'client_id' => $a->client_id,
            'enabled' => (bool) $a->enabled,
            'settings' => $a->settings ?? [],
            // Decrypted here from the local APP_KEY; re-encrypted by the
            // importing side with its own APP_KEY.
            'credentials' => $a->credentials ?? [],
        ])->toArray();

        $payload = json_encode([
            'format' => 'intelliconops-credentials-v1',
            'exported_at' => now()->toIso8601String(),
            'app_name' => config('app.name'),
            'accounts' => $accounts,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $iterations = max(1, (int) ($this->option('iterations') ?: 200000));
        $salt = random_bytes(16);
        $ciphertext = $this->encrypt($passphrase, $payload, $salt, $iterations);

        $bundle = json_encode([
            'format' => 'intelliconops-credentials-v1',
            'kdf' => [
                'algorithm' => 'pbkdf2-sha256',
                'iterations' => $iterations,
                'salt' => base64_encode($salt),
            ],
            'ciphertext' => $ciphertext,
        ], JSON_UNESCAPED_SLASHES);

        if (file_put_contents($path, $bundle) === false) {
            $this->error("Could not write bundle to: {$path}");

            return self::FAILURE;
        }

        $this->info("Exported credentials bundle to: {$path}");
        $this->info('Accounts exported: '.count($accounts));
        foreach ($accounts as $a) {
            $hasCreds = ! empty($a['credentials']) ? 'secrets' : 'metadata only';
            $this->line("  - {$a['provider']} ({$a['name']}) — {$hasCreds}");
        }

        return self::SUCCESS;
    }

    private function resolvePassphrase(): ?string
    {
        $file = $this->option('passphrase-file');
        if ($file) {
            if (! is_readable($file)) {
                $this->error("Passphrase file is not readable: {$file}");

                return null;
            }
            $value = trim((string) file_get_contents($file));
            if ($value === '') {
                $this->error('Passphrase file is empty.');

                return null;
            }

            return $value;
        }

        $env = getenv('CREDENTIALS_PASSPHRASE');
        if ($env !== false && $env !== '') {
            return $env;
        }

        return $this->secret('Transport passphrase');
    }

    private function encrypt(string $passphrase, string $plaintext, string $salt, int $iterations): string
    {
        $key = hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);

        return (new Encrypter($key, 'aes-256-gcm'))->encryptString($plaintext);
    }
}
