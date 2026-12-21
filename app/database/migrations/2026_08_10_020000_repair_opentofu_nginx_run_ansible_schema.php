<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $blueprint = DB::table('blueprints')->where('name', 'azure-opentofu-nginx')->first();
        if (! $blueprint) {
            return;
        }

        $schema = $this->decode($blueprint->schema);
        $defaults = $this->decode($blueprint->defaults);
        if (! array_key_exists('run_ansible', $defaults) || isset($schema['properties']['run_ansible'])) {
            return;
        }

        $schema['properties']['run_ansible'] = [
            'type' => 'boolean',
            'title' => 'Run Ansible baseline',
            'description' => 'Apply the Blueprint workflow configuration after provisioning.',
            'default' => (bool) $defaults['run_ansible'],
        ];
        $uiHints = $this->decode($blueprint->ui_hints);
        $order = array_values(array_filter($uiHints['order'] ?? [], fn ($field) => is_string($field)));
        if (! in_array('run_ansible', $order, true)) {
            $order[] = 'run_ansible';
        }
        $uiHints['order'] = $order;

        DB::table('blueprints')->where('id', $blueprint->id)->update([
            'schema' => json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'ui_hints' => json_encode($uiHints, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'validation_status' => 'stale',
            'validated_at' => null,
            'validated_by' => null,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Historical Blueprint data is not made invalid again on rollback.
    }

    private function decode(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }
};
