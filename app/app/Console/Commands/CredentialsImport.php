<?php

namespace App\Console\Commands;

use App\Models\CloudAccount;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;

class CredentialsImport extends Command
{
    protected $signature = 'credentials:import
                            {file : Path to the encrypted bundle}
                            {--passphrase-file= : File whose first line is the transport passphrase}
                            {--dry-run : Decrypt and show what would be imported without writing}';

    protected $description = 'Import cloud-account credentials from an encrypted bundle (re-encrypted to the local APP_KEY)';

    public function handle(): int
    {
        $path = $this->argument('file');
        if (! is_readable($path)) {
            $this->error("Bundle not readable: {$path}");

            return self::FAILURE;
        }

        $passphrase = $this->resolvePassphrase();
        if ($passphrase === null) {
            return self::FAILURE;
        }

        $bundle = json_decode((string) file_get_contents($path), true);
        if (! is_array($bundle) || ($bundle['format'] ?? null) !== 'intelliconops-credentials-v1') {
            $this->error('Not a valid credentials bundle (missing format marker).');

            return self::FAILURE;
        }

        try {
            $plaintext = $this->decrypt($passphrase, $bundle);
            $payload = json_decode($plaintext, true);
        } catch (\Throwable $e) {
            $this->error('Decryption failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $accounts = $payload['accounts'] ?? [];
        if (! is_array($accounts)) {
            $this->error('Bundle payload is malformed.');

            return self::FAILURE;
        }

        $this->info("Bundle exported from: {$payload['app_name']} at {$payload['exported_at']}");
        $this->newLine();
        $this->table(
            ['Provider', 'Name', 'Secrets'],
            array_map(fn ($a) => [
                $a['provider'] ?? '?',
                $a['name'] ?? '?',
                empty($a['credentials'] ?? []) ? 'metadata only' : 'yes',
            ], $accounts)
        );

        if ($this->option('dry-run')) {
            $this->info('Dry run — no changes written.');

            return self::SUCCESS;
        }

        $createdBy = $this->resolveOwner();
        if ($createdBy === null) {
            $this->error('No local user exists to own imported accounts. Create an administrator first.');

            return self::FAILURE;
        }

        $imported = 0;
        $updated = 0;

        foreach ($accounts as $data) {
            $attributes = [
                'tenant_id' => $data['tenant_id'] ?? null,
                'subscription_id' => $data['subscription_id'] ?? null,
                'client_id' => $data['client_id'] ?? null,
                'enabled' => $data['enabled'] ?? true,
                'settings' => $data['settings'] ?? [],
                // Re-encrypted here with the local APP_KEY via the
                // encrypted:array cast on the model.
                'credentials' => $data['credentials'] ?? [],
            ];

            $account = CloudAccount::query()
                ->where('provider', $data['provider'])
                ->where('name', $data['name'])
                ->first();

            if ($account) {
                $account->fill($attributes)->save();
                $updated++;
            } else {
                CloudAccount::query()->create($attributes + [
                    'provider' => $data['provider'],
                    'name' => $data['name'],
                    'created_by' => $createdBy,
                ]);
                $imported++;
            }
        }

        $this->newLine();
        $this->info("Cloud accounts: {$imported} imported, {$updated} updated.");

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

    private function decrypt(string $passphrase, array $bundle): string
    {
        $salt = base64_decode((string) ($bundle['kdf']['salt'] ?? ''), true);
        $iterations = max(1, (int) ($bundle['kdf']['iterations'] ?? 0));
        if ($salt === false || $iterations < 1) {
            throw new \RuntimeException('Invalid KDF parameters.');
        }

        $key = hash_pbkdf2('sha256', $passphrase, $salt, $iterations, 32, true);

        return (new Encrypter($key, 'aes-256-gcm'))->decryptString($bundle['ciphertext']);
    }

    private function resolveOwner(): ?int
    {
        $adminRoleId = Role::where('name', 'administrator')->value('id');

        return User::query()
            ->where('active', true)
            ->where('role_id', $adminRoleId)
            ->orderBy('id')
            ->value('id')
            ?? User::query()->orderBy('id')->value('id');
    }
}
