<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('provider')->default('azure');
            $table->string('tenant_id')->nullable();
            $table->string('subscription_id')->nullable();
            $table->string('client_id')->nullable();
            $table->text('credentials')->nullable();
            $table->jsonb('settings')->nullable();
            $table->boolean('enabled')->default(true);
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();
            $table->unique(['provider', 'name']);
        });

        Schema::create('vm_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->foreignId('owner_user_id')->constrained('users');
            $table->foreignId('cloud_account_id')->constrained()->restrictOnDelete();
            $table->string('region')->default('uksouth');
            $table->string('resource_group_name');
            $table->decimal('monthly_budget', 12, 2)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('user_vm_group', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vm_group_id')->constrained()->cascadeOnDelete();
            $table->string('role')->default('vm_viewer');
            $table->timestamps();
            $table->primary(['user_id', 'vm_group_id']);
        });

        Schema::create('virtual_machines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vm_group_id')->constrained()->restrictOnDelete();
            $table->foreignId('cloud_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('owner_user_id')->constrained('users')->restrictOnDelete();
            $table->string('name');
            $table->string('provider')->default('azure');
            $table->string('external_id')->nullable()->unique();
            $table->string('status')->default('draft')->index();
            $table->string('region');
            $table->string('resource_group_name');
            $table->string('size')->default('Standard_B2s');
            $table->string('image')->default('Canonical:ubuntu-24_04-lts:server:latest');
            $table->unsignedInteger('os_disk_gb')->default(32);
            $table->jsonb('network')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->ipAddress('private_ip')->nullable();
            $table->ipAddress('public_ip')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['cloud_account_id', 'name']);
        });

        Schema::create('provisioning_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('virtual_machine_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by')->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->string('action');
            $table->string('status')->default('queued')->index();
            $table->jsonb('request')->nullable();
            $table->jsonb('result')->nullable();
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('provisioning_job_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provisioning_job_id')->constrained()->cascadeOnDelete();
            $table->string('level')->default('info');
            $table->string('phase');
            $table->text('message');
            $table->unsignedSmallInteger('progress')->default(0);
            $table->jsonb('context')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action')->index();
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->ipAddress('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['auditable_type', 'auditable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('provisioning_job_events');
        Schema::dropIfExists('provisioning_jobs');
        Schema::dropIfExists('virtual_machines');
        Schema::dropIfExists('user_vm_group');
        Schema::dropIfExists('vm_groups');
        Schema::dropIfExists('cloud_accounts');
    }
};
