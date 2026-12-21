<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blueprints', function (Blueprint $table) {
            $table->string('base_version')->nullable()->after('version');
            $table->unsignedBigInteger('revision')->default(1)->after('status');
            $table->string('bundle_checksum', 64)->nullable()->after('revision');
            $table->string('validation_status', 24)->default('not_validated')->after('bundle_checksum');
            $table->timestamp('validated_at')->nullable()->after('validation_status');
            $table->foreignId('validated_by')->nullable()->after('validated_at')->constrained('users')->nullOnDelete();
            $table->foreignId('last_edited_by')->nullable()->after('validated_by')->constrained('users')->nullOnDelete();
        });

        Schema::table('blueprint_versions', function (Blueprint $table) {
            $table->string('bundle_checksum', 64)->nullable()->after('workflow_checksum');
            $table->jsonb('validation_summary')->nullable()->after('bundle_checksum');
            $table->foreignId('validated_by')->nullable()->after('validation_summary')->constrained('users')->nullOnDelete();
        });

        Schema::create('blueprint_validation_runs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('blueprint_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('blueprint_revision');
            $table->string('bundle_checksum', 64);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 24)->index();
            $table->jsonb('checks')->nullable();
            $table->string('worker_version')->nullable();
            $table->string('policy_version')->default('blueprint-studio-v1');
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['blueprint_id', 'blueprint_revision']);
        });

        $decode = static function (mixed $value, mixed $fallback): mixed {
            if ($value === null) {
                return $fallback;
            }
            if (is_string($value)) {
                return json_decode($value, true) ?? $fallback;
            }

            return (array) $value;
        };
        $normalize = static function (mixed $value) use (&$normalize): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (array_is_list($value)) {
                return array_map($normalize, $value);
            }
            ksort($value);

            return array_map($normalize, $value);
        };
        $source = static function (object $blueprint, ?object $version = null) use ($decode): array {
            $record = $version ?? $blueprint;

            return [
                'apiVersion' => 'intelliconops.io/v1',
                'kind' => 'Blueprint',
                'metadata' => [
                    'name' => $blueprint->name,
                    'label' => $blueprint->label,
                    'category' => $blueprint->category,
                    'description' => $blueprint->description,
                    'icon' => $blueprint->icon,
                    'version' => $record->version,
                ],
                'spec' => [
                    'provider' => $blueprint->provider,
                    'requires_approval' => (bool) $blueprint->requires_approval,
                    'schema' => $decode($record->schema, []),
                    'defaults' => $decode($record->defaults, []),
                    'ui_hints' => $decode($record->ui_hints, []),
                    'day2_actions' => $decode($record->day2_actions, []),
                    'workflow_definition' => $decode($record->workflow_definition ?? null, null),
                    'maintenance_actions' => $decode($record->maintenance_actions ?? null, []),
                ],
            ];
        };

        DB::table('blueprints')->orderBy('id')->each(function (object $blueprint) use ($normalize, $source) {
            $checksum = hash('sha256', json_encode($normalize($source($blueprint)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            DB::table('blueprints')->where('id', $blueprint->id)->update(['bundle_checksum' => $checksum]);

            DB::table('blueprint_versions')->where('blueprint_id', $blueprint->id)->orderBy('id')->each(
                function (object $version) use ($blueprint, $normalize, $source) {
                    $checksum = hash('sha256', json_encode($normalize($source($blueprint, $version)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                    DB::table('blueprint_versions')->where('id', $version->id)->update(['bundle_checksum' => $checksum]);
                }
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blueprint_validation_runs');

        Schema::table('blueprint_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('validated_by');
            $table->dropColumn(['bundle_checksum', 'validation_summary']);
        });

        Schema::table('blueprints', function (Blueprint $table) {
            $table->dropConstrainedForeignId('validated_by');
            $table->dropConstrainedForeignId('last_edited_by');
            $table->dropColumn([
                'base_version', 'revision', 'bundle_checksum', 'validation_status', 'validated_at',
            ]);
        });
    }
};
