<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, string> */
    private const APPEND_ONLY_TABLES = [
        'blueprint_execution_observations',
    ];

    /** @var array<int, string> */
    private const DECISION_TABLES = [
        'blueprint_change_decisions',
        'blueprint_execution_decisions',
        'blueprint_operational_decisions',
    ];

    public function up(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => $this->protectPostgres(),
            'sqlite' => $this->protectSqlite(),
            default => null,
        };
    }

    public function down(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => $this->unprotectPostgres(),
            'sqlite' => $this->unprotectSqlite(),
            default => null,
        };
    }

    private function protectPostgres(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION intelliconops_reject_governance_history_mutation()
RETURNS trigger AS $$
BEGIN
    RAISE EXCEPTION 'Governance history is append-only.' USING ERRCODE = 'integrity_constraint_violation';
END;
$$ LANGUAGE plpgsql;
SQL);

        foreach (self::APPEND_ONLY_TABLES as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION intelliconops_reject_governance_history_mutation()");
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION intelliconops_protect_governance_decision()
RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'UPDATE'
        AND OLD.actor_id IS NOT NULL
        AND NEW.actor_id IS NULL
        AND (to_jsonb(NEW) - 'actor_id') = (to_jsonb(OLD) - 'actor_id') THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Governance decisions are append-only.' USING ERRCODE = 'integrity_constraint_violation';
END;
$$ LANGUAGE plpgsql;
SQL);

        foreach (self::DECISION_TABLES as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION intelliconops_protect_governance_decision()");
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION intelliconops_protect_blueprint_change_review()
RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Blueprint review history must be retained.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF NEW.blueprint_id IS DISTINCT FROM OLD.blueprint_id
        OR NEW.validation_run_id IS DISTINCT FROM OLD.validation_run_id
        OR NEW.version IS DISTINCT FROM OLD.version
        OR NEW.revision IS DISTINCT FROM OLD.revision
        OR NEW.bundle_checksum IS DISTINCT FROM OLD.bundle_checksum
        OR NEW.source_bundle IS DISTINCT FROM OLD.source_bundle
        OR NEW.base_source IS DISTINCT FROM OLD.base_source
        OR NEW.contributor_ids IS DISTINCT FROM OLD.contributor_ids
        OR NEW.adoption_version_id IS DISTINCT FROM OLD.adoption_version_id
        OR NEW.source_provenance IS DISTINCT FROM OLD.source_provenance
        OR NEW.created_at IS DISTINCT FROM OLD.created_at
        OR (NEW.submitted_by IS DISTINCT FROM OLD.submitted_by AND NOT (OLD.submitted_by IS NOT NULL AND NEW.submitted_by IS NULL)) THEN
        RAISE EXCEPTION 'Submitted Blueprint review content is immutable.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER blueprint_change_reviews_protected
BEFORE UPDATE OR DELETE ON blueprint_change_reviews
FOR EACH ROW EXECUTE FUNCTION intelliconops_protect_blueprint_change_review();
SQL);

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION intelliconops_protect_approved_blueprint_version()
RETURNS trigger AS $$
BEGIN
    IF OLD.approved_review_id IS NULL THEN
        IF TG_OP = 'DELETE' THEN
            RETURN OLD;
        END IF;
        RETURN NEW;
    END IF;
    IF TG_OP = 'DELETE'
        OR (to_jsonb(NEW) - 'created_by' - 'validated_by') IS DISTINCT FROM (to_jsonb(OLD) - 'created_by' - 'validated_by')
        OR (NEW.created_by IS DISTINCT FROM OLD.created_by AND NOT (OLD.created_by IS NOT NULL AND NEW.created_by IS NULL))
        OR (NEW.validated_by IS DISTINCT FROM OLD.validated_by AND NOT (OLD.validated_by IS NOT NULL AND NEW.validated_by IS NULL)) THEN
        RAISE EXCEPTION 'An independently approved Blueprint version is immutable and must be retained.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER approved_blueprint_versions_protected
BEFORE UPDATE OR DELETE ON blueprint_versions
FOR EACH ROW EXECUTE FUNCTION intelliconops_protect_approved_blueprint_version();
SQL);

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION intelliconops_protect_worker_execution_grant()
RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Worker execution grant history must be retained.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    IF NEW.id IS DISTINCT FROM OLD.id
        OR NEW.blueprint_version_id IS DISTINCT FROM OLD.blueprint_version_id
        OR NEW.blueprint_execution_decision_id IS DISTINCT FROM OLD.blueprint_execution_decision_id
        OR NEW.operation_key IS DISTINCT FROM OLD.operation_key
        OR NEW.endpoint IS DISTINCT FROM OLD.endpoint
        OR NEW.authority IS DISTINCT FROM OLD.authority
        OR NEW.body_checksum IS DISTINCT FROM OLD.body_checksum
        OR NEW.claims IS DISTINCT FROM OLD.claims
        OR NEW.expires_at IS DISTINCT FROM OLD.expires_at
        OR NEW.created_at IS DISTINCT FROM OLD.created_at
        OR (NEW.provisioning_job_id IS DISTINCT FROM OLD.provisioning_job_id AND NOT (OLD.provisioning_job_id IS NOT NULL AND NEW.provisioning_job_id IS NULL))
        OR (NEW.consumed_at IS DISTINCT FROM OLD.consumed_at AND NOT (OLD.consumed_at IS NULL AND NEW.consumed_at IS NOT NULL))
        OR ((NEW.response_received_at IS DISTINCT FROM OLD.response_received_at OR NEW.response_status IS DISTINCT FROM OLD.response_status)
            AND NOT (OLD.response_received_at IS NULL AND OLD.response_status IS NULL AND NEW.response_received_at IS NOT NULL AND NEW.response_status IS NOT NULL)) THEN
        RAISE EXCEPTION 'Issued worker execution grant fields and lifecycle events are immutable.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER worker_execution_grants_protected
BEFORE UPDATE OR DELETE ON worker_execution_grants
FOR EACH ROW EXECUTE FUNCTION intelliconops_protect_worker_execution_grant();
SQL);

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION intelliconops_protect_request_snapshot()
RETURNS trigger AS $$
BEGIN
    IF TG_OP = 'DELETE'
        OR (to_jsonb(NEW) - 'virtual_machine_id' - 'blueprint_id' - 'requested_by') IS DISTINCT FROM (to_jsonb(OLD) - 'virtual_machine_id' - 'blueprint_id' - 'requested_by')
        OR (NEW.virtual_machine_id IS DISTINCT FROM OLD.virtual_machine_id AND NOT (OLD.virtual_machine_id IS NOT NULL AND NEW.virtual_machine_id IS NULL))
        OR (NEW.blueprint_id IS DISTINCT FROM OLD.blueprint_id AND NOT (OLD.blueprint_id IS NOT NULL AND NEW.blueprint_id IS NULL))
        OR (NEW.requested_by IS DISTINCT FROM OLD.requested_by AND NOT (OLD.requested_by IS NOT NULL AND NEW.requested_by IS NULL)) THEN
        RAISE EXCEPTION 'Request snapshots are immutable and must be retained.' USING ERRCODE = 'integrity_constraint_violation';
    END IF;
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER request_snapshots_protected
BEFORE UPDATE OR DELETE ON request_snapshots
FOR EACH ROW EXECUTE FUNCTION intelliconops_protect_request_snapshot();
SQL);
    }

    private function protectSqlite(): void
    {
        foreach (self::APPEND_ONLY_TABLES as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_append_only_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'Governance history is append-only.'); END");
            DB::unprepared("CREATE TRIGGER {$table}_append_only_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'Governance history is append-only.'); END");
        }

        foreach (self::DECISION_TABLES as $table) {
            $unchanged = $this->sqliteColumnsUnchangedExcept($table, ['actor_id']);
            $allowedActorRemoval = "OLD.actor_id IS NOT NULL AND NEW.actor_id IS NULL AND {$unchanged}";
            DB::unprepared("CREATE TRIGGER {$table}_append_only_update BEFORE UPDATE ON {$table} WHEN NOT ({$allowedActorRemoval}) BEGIN SELECT RAISE(ABORT, 'Governance decisions are append-only.'); END");
            DB::unprepared("CREATE TRIGGER {$table}_append_only_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'Governance decisions are append-only.'); END");
        }

        $reviewFields = [
            'blueprint_id', 'validation_run_id', 'version', 'revision', 'bundle_checksum',
            'id', 'source_bundle', 'base_source', 'contributor_ids',
            'adoption_version_id', 'source_provenance', 'created_at',
        ];
        $reviewChanged = implode(' OR ', array_map(fn (string $field) => "NOT (NEW.{$field} IS OLD.{$field})", $reviewFields));
        $invalidSubmitterTransition = '(NOT (NEW.submitted_by IS OLD.submitted_by) AND NOT (OLD.submitted_by IS NOT NULL AND NEW.submitted_by IS NULL))';
        DB::unprepared("CREATE TRIGGER blueprint_change_reviews_immutable_update BEFORE UPDATE ON blueprint_change_reviews WHEN {$reviewChanged} OR {$invalidSubmitterTransition} BEGIN SELECT RAISE(ABORT, 'Submitted Blueprint review content is immutable.'); END");
        DB::unprepared("CREATE TRIGGER blueprint_change_reviews_retained BEFORE DELETE ON blueprint_change_reviews BEGIN SELECT RAISE(ABORT, 'Blueprint review history must be retained.'); END");

        $versionUnchanged = $this->sqliteColumnsUnchangedExcept('blueprint_versions', ['created_by', 'validated_by']);
        $createdByTransition = '(NEW.created_by IS OLD.created_by OR (OLD.created_by IS NOT NULL AND NEW.created_by IS NULL))';
        $validatedByTransition = '(NEW.validated_by IS OLD.validated_by OR (OLD.validated_by IS NOT NULL AND NEW.validated_by IS NULL))';
        DB::unprepared("CREATE TRIGGER approved_blueprint_versions_immutable_update BEFORE UPDATE ON blueprint_versions WHEN OLD.approved_review_id IS NOT NULL AND NOT ({$versionUnchanged} AND {$createdByTransition} AND {$validatedByTransition}) BEGIN SELECT RAISE(ABORT, 'An independently approved Blueprint version is immutable.'); END");
        DB::unprepared("CREATE TRIGGER approved_blueprint_versions_retained BEFORE DELETE ON blueprint_versions WHEN OLD.approved_review_id IS NOT NULL BEGIN SELECT RAISE(ABORT, 'An independently approved Blueprint version must be retained.'); END");

        $grantFields = [
            'id', 'blueprint_version_id', 'blueprint_execution_decision_id',
            'operation_key', 'endpoint', 'authority', 'body_checksum', 'claims', 'expires_at', 'created_at',
        ];
        $grantChanged = implode(' OR ', array_map(fn (string $field) => "NOT (NEW.{$field} IS OLD.{$field})", $grantFields));
        $invalidJobTransition = '(NOT (NEW.provisioning_job_id IS OLD.provisioning_job_id) AND NOT (OLD.provisioning_job_id IS NOT NULL AND NEW.provisioning_job_id IS NULL))';
        $invalidConsumedTransition = '(NOT (NEW.consumed_at IS OLD.consumed_at) AND NOT (OLD.consumed_at IS NULL AND NEW.consumed_at IS NOT NULL))';
        $invalidResponseTransition = '((NOT (NEW.response_received_at IS OLD.response_received_at) OR NOT (NEW.response_status IS OLD.response_status)) AND NOT (OLD.response_received_at IS NULL AND OLD.response_status IS NULL AND NEW.response_received_at IS NOT NULL AND NEW.response_status IS NOT NULL))';
        DB::unprepared("CREATE TRIGGER worker_execution_grants_immutable_update BEFORE UPDATE ON worker_execution_grants WHEN {$grantChanged} OR {$invalidJobTransition} OR {$invalidConsumedTransition} OR {$invalidResponseTransition} BEGIN SELECT RAISE(ABORT, 'Issued worker execution grant fields and lifecycle events are immutable.'); END");
        DB::unprepared("CREATE TRIGGER worker_execution_grants_retained BEFORE DELETE ON worker_execution_grants BEGIN SELECT RAISE(ABORT, 'Worker execution grant history must be retained.'); END");

        $snapshotUnchanged = $this->sqliteColumnsUnchangedExcept('request_snapshots', ['virtual_machine_id', 'blueprint_id', 'requested_by']);
        $vmTransition = '(NEW.virtual_machine_id IS OLD.virtual_machine_id OR (OLD.virtual_machine_id IS NOT NULL AND NEW.virtual_machine_id IS NULL))';
        $blueprintTransition = '(NEW.blueprint_id IS OLD.blueprint_id OR (OLD.blueprint_id IS NOT NULL AND NEW.blueprint_id IS NULL))';
        $requesterTransition = '(NEW.requested_by IS OLD.requested_by OR (OLD.requested_by IS NOT NULL AND NEW.requested_by IS NULL))';
        DB::unprepared("CREATE TRIGGER request_snapshots_immutable_update BEFORE UPDATE ON request_snapshots WHEN NOT ({$snapshotUnchanged} AND {$vmTransition} AND {$blueprintTransition} AND {$requesterTransition}) BEGIN SELECT RAISE(ABORT, 'Request snapshots are immutable.'); END");
        DB::unprepared("CREATE TRIGGER request_snapshots_retained BEFORE DELETE ON request_snapshots BEGIN SELECT RAISE(ABORT, 'Request snapshots must be retained.'); END");
    }

    private function unprotectPostgres(): void
    {
        foreach (self::APPEND_ONLY_TABLES as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_append_only ON {$table}");
        }
        foreach (self::DECISION_TABLES as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_append_only ON {$table}");
        }
        DB::unprepared('DROP TRIGGER IF EXISTS blueprint_change_reviews_protected ON blueprint_change_reviews');
        DB::unprepared('DROP TRIGGER IF EXISTS approved_blueprint_versions_protected ON blueprint_versions');
        DB::unprepared('DROP TRIGGER IF EXISTS worker_execution_grants_protected ON worker_execution_grants');
        DB::unprepared('DROP TRIGGER IF EXISTS request_snapshots_protected ON request_snapshots');
        DB::unprepared('DROP FUNCTION IF EXISTS intelliconops_reject_governance_history_mutation()');
        DB::unprepared('DROP FUNCTION IF EXISTS intelliconops_protect_governance_decision()');
        DB::unprepared('DROP FUNCTION IF EXISTS intelliconops_protect_blueprint_change_review()');
        DB::unprepared('DROP FUNCTION IF EXISTS intelliconops_protect_approved_blueprint_version()');
        DB::unprepared('DROP FUNCTION IF EXISTS intelliconops_protect_worker_execution_grant()');
        DB::unprepared('DROP FUNCTION IF EXISTS intelliconops_protect_request_snapshot()');
    }

    private function unprotectSqlite(): void
    {
        foreach (self::APPEND_ONLY_TABLES as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_append_only_update");
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_append_only_delete");
        }
        foreach (self::DECISION_TABLES as $table) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_append_only_update");
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_append_only_delete");
        }
        foreach ([
            'blueprint_change_reviews_immutable_update',
            'blueprint_change_reviews_retained',
            'approved_blueprint_versions_immutable_update',
            'approved_blueprint_versions_retained',
            'worker_execution_grants_immutable_update',
            'worker_execution_grants_retained',
            'request_snapshots_immutable_update',
            'request_snapshots_retained',
        ] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        }
    }

    /** @param  array<int, string>  $excluded */
    private function sqliteColumnsUnchangedExcept(string $table, array $excluded): string
    {
        return collect(Schema::getColumnListing($table))
            ->reject(fn (string $column) => in_array($column, $excluded, true))
            ->map(fn (string $column) => "NEW.{$column} IS OLD.{$column}")
            ->implode(' AND ');
    }
};
