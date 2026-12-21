<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $blueprintId = DB::table('blueprints')->where('name', 'azure-opentofu-nginx')->value('id');
        if (! $blueprintId) {
            return;
        }

        DB::table('blueprint_versions')
            ->where('blueprint_id', $blueprintId)
            ->eachById(function (object $version): void {
                $schema = $this->decode($version->schema);
                $defaults = $this->decode($version->defaults);
                if (! array_key_exists('run_ansible', $defaults) || isset($schema['properties']['run_ansible'])) {
                    return;
                }

                $schema['properties']['run_ansible'] = [
                    'type' => 'boolean',
                    'title' => 'Run Ansible baseline',
                    'description' => 'Apply the standard OS hardening playbook after provisioning.',
                    'default' => (bool) $defaults['run_ansible'],
                ];
                DB::table('blueprint_versions')->where('id', $version->id)->update([
                    'schema' => json_encode($schema, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        $blueprintId = DB::table('blueprints')->where('name', 'azure-opentofu-nginx')->value('id');
        if (! $blueprintId) {
            return;
        }

        DB::table('blueprint_versions')
            ->where('blueprint_id', $blueprintId)
            ->eachById(function (object $version): void {
                $schema = $this->decode($version->schema);
                if (! isset($schema['properties']['run_ansible'])) {
                    return;
                }
                unset($schema['properties']['run_ansible']);
                DB::table('blueprint_versions')->where('id', $version->id)->update([
                    'schema' => json_encode($schema, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
            });
    }

    private function decode(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        return is_string($value) ? (json_decode($value, true) ?? []) : [];
    }
};
