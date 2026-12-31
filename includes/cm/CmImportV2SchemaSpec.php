<?php
declare(strict_types=1);

namespace Cm;

/**
 * Versioned Exact Schema Specification for Migration 152 (FG-AUD-02 / AUD-R1-02).
 *
 * Derived directly from `database/migrations/152_cm_import_v2_and_option_c_snapshots.sql`
 * and verified against MariaDB 10.11 information_schema metadata.
 * Enforces exact COLUMN_TYPE (lengths, precision/scale, UNSIGNED, ENUM members),
 * nullability, defaults, normalized GENERATED EXPRESSIONs, PKs, unique & supporting
 * indexes (column order & BTREE type), FK targets & referential actions, and InnoDB engine.
 */
final class CmImportV2SchemaSpec
{
    public const SPEC_VERSION = 'm152-v2.0.0';
    public const MIGRATION_SETTING_NAME = 'cm_migration_152_version';
    public const APPROVED_MIGRATION_VERSION = '152';

    /**
     * @return array<string,mixed>
     */
    public static function getSpecification(): array
    {
        return [
            'spec_version' => self::SPEC_VERSION,
            'migration_setting' => self::MIGRATION_SETTING_NAME,
            'approved_migration_version' => self::APPROVED_MIGRATION_VERSION,
            'tables' => [
                'cm_external_source_map' => [
                    'engine' => 'InnoDB',
                    'primary_key' => ['id'],
                    'columns' => [
                        'id' => ['column_type' => 'bigint(20) unsigned', 'nullable' => 'NO'],
                        'source_system' => ['column_type' => 'varchar(64)', 'nullable' => 'NO'],
                        'source_entity_type' => ['column_type' => "enum('CONTROL_FAMILY','SECURITY_CONTROL','CONTROL_MEASURE')", 'nullable' => 'NO'],
                        'external_source_id' => ['column_type' => 'varchar(128)', 'nullable' => 'NO'],
                        'internal_entity_type' => ['column_type' => "enum('CONTROL_FAMILY','SECURITY_CONTROL','CONTROL_MEASURE')", 'nullable' => 'NO'],
                        'internal_entity_id' => ['column_type' => 'int(11)', 'nullable' => 'NO'],
                        'source_content_hash' => ['column_type' => 'char(64)', 'nullable' => 'NO'],
                        'source_version_label' => ['column_type' => 'varchar(64)', 'nullable' => 'YES'],
                        'import_batch_id' => ['column_type' => 'bigint(20) unsigned', 'nullable' => 'YES'],
                        'mapping_status' => ['column_type' => "enum('ACTIVE','SUPERSEDED','REVOKED')", 'nullable' => 'NO', 'default' => 'ACTIVE'],
                        'active_source_key' => [
                            'column_type' => 'varchar(255)',
                            'nullable' => 'YES',
                            'generated' => true,
                            'generated_expression' => "case when `mapping_status` = 'ACTIVE' then concat(`source_system`,':',`source_entity_type`,':',`external_source_id`) else NULL end",
                        ],
                        'created_by' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO', 'default' => '0'],
                        'updated_by' => ['column_type' => 'int(10) unsigned', 'nullable' => 'YES'],
                        'created_at' => ['column_type' => 'datetime', 'nullable' => 'NO'],
                        'updated_at' => ['column_type' => 'datetime', 'nullable' => 'YES'],
                    ],
                    'unique_indexes' => [
                        'uq_cesm_active_source' => ['cols' => ['active_source_key'], 'type' => 'BTREE'],
                    ],
                    'supporting_indexes' => [
                        'idx_cesm_internal' => ['cols' => ['internal_entity_type', 'internal_entity_id', 'mapping_status'], 'type' => 'BTREE'],
                        'idx_cesm_batch' => ['cols' => ['import_batch_id'], 'type' => 'BTREE'],
                    ],
                    'foreign_keys' => [],
                ],
                'cm_import_batches' => [
                    'engine' => 'InnoDB',
                    'primary_key' => ['id'],
                    'columns' => [
                        'id' => ['column_type' => 'bigint(20) unsigned', 'nullable' => 'NO'],
                        'operation_id' => ['column_type' => 'char(36)', 'nullable' => 'NO'],
                        'import_mode' => ['column_type' => "enum('CF_ONLY','SC_ONLY','CM_NEW_ONLY','LEGACY_BIND','FULL_HIERARCHY')", 'nullable' => 'NO'],
                        'source_system' => ['column_type' => 'varchar(64)', 'nullable' => 'NO', 'default' => 'EXCEL_V2'],
                        'file_name' => ['column_type' => 'varchar(255)', 'nullable' => 'YES'],
                        'file_size_bytes' => ['column_type' => 'int(10) unsigned', 'nullable' => 'YES'],
                        'file_sha256' => ['column_type' => 'char(64)', 'nullable' => 'YES'],
                        'preview_token' => ['column_type' => 'char(64)', 'nullable' => 'YES'],
                        'parent_batch_id' => ['column_type' => 'bigint(20) unsigned', 'nullable' => 'YES'],
                        'status' => ['column_type' => "enum('PREVIEWED','AWAITING_CONFLICT_RESOLUTION','RUNNING','COMPLETED','FAILED','ROLLED_BACK','CANCELLED')", 'nullable' => 'NO', 'default' => 'PREVIEWED'],
                        'total_items' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO', 'default' => '0'],
                        'created_count' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO', 'default' => '0'],
                        'reused_count' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO', 'default' => '0'],
                        'associated_count' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO', 'default' => '0'],
                        'conflict_count' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO', 'default' => '0'],
                        'skipped_count' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO', 'default' => '0'],
                        'failed_count' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO', 'default' => '0'],
                        'error_summary' => ['column_type' => 'text', 'nullable' => 'YES'],
                        'initiated_by' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO'],
                        'started_at' => ['column_type' => 'datetime', 'nullable' => 'NO'],
                        'completed_at' => ['column_type' => 'datetime', 'nullable' => 'YES'],
                    ],
                    'unique_indexes' => [
                        'uq_cib_operation' => ['cols' => ['operation_id'], 'type' => 'BTREE'],
                    ],
                    'supporting_indexes' => [
                        'idx_cib_status_started' => ['cols' => ['status', 'started_at'], 'type' => 'BTREE'],
                        'idx_cib_actor' => ['cols' => ['initiated_by', 'started_at'], 'type' => 'BTREE'],
                        'idx_cib_file_hash' => ['cols' => ['file_sha256'], 'type' => 'BTREE'],
                    ],
                    'foreign_keys' => [],
                ],
                'cm_import_batch_items' => [
                    'engine' => 'InnoDB',
                    'primary_key' => ['id'],
                    'columns' => [
                        'id' => ['column_type' => 'bigint(20) unsigned', 'nullable' => 'NO'],
                        'batch_id' => ['column_type' => 'bigint(20) unsigned', 'nullable' => 'NO'],
                        'sheet_name' => ['column_type' => 'varchar(64)', 'nullable' => 'YES'],
                        'row_number' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO', 'default' => '0'],
                        'entity_type' => ['column_type' => "enum('CONTROL_FAMILY','SECURITY_CONTROL','CONTROL_MEASURE','ASSOCIATION')", 'nullable' => 'NO'],
                        'external_source_id' => ['column_type' => 'varchar(128)', 'nullable' => 'YES'],
                        'operation_type' => ['column_type' => "enum('CREATE_NEW','BIND_EXISTING','ASSOCIATE','REUSE_EXISTING','CONFLICT','SKIP','ERROR')", 'nullable' => 'NO'],
                        'item_status' => ['column_type' => "enum('PENDING','AWAITING_RESOLUTION','SUCCEEDED','SKIPPED','FAILED')", 'nullable' => 'NO', 'default' => 'PENDING'],
                        'internal_entity_id' => ['column_type' => 'int(11)', 'nullable' => 'YES'],
                        'expected_catalog_row_version' => ['column_type' => 'int(10) unsigned', 'nullable' => 'YES'],
                        'assigned_business_code' => ['column_type' => 'varchar(64)', 'nullable' => 'YES'],
                        'conflict_resolution' => ['column_type' => "enum('KEEP_EXISTING','ACCEPT_SOURCE_CHANGES','SKIP_ITEM','CANCEL_BATCH')", 'nullable' => 'YES'],
                        'resolved_by' => ['column_type' => 'int(10) unsigned', 'nullable' => 'YES'],
                        'resolved_at' => ['column_type' => 'datetime', 'nullable' => 'YES'],
                        'resolution_reason' => ['column_type' => 'varchar(500)', 'nullable' => 'YES'],
                        'error_code' => ['column_type' => 'varchar(64)', 'nullable' => 'YES'],
                        'error_message' => ['column_type' => 'text', 'nullable' => 'YES'],
                        'created_at' => ['column_type' => 'datetime', 'nullable' => 'NO'],
                    ],
                    'unique_indexes' => [],
                    'supporting_indexes' => [
                        'idx_cibi_batch_row' => ['cols' => ['batch_id', 'row_number'], 'type' => 'BTREE'],
                        'idx_cibi_status' => ['cols' => ['batch_id', 'item_status'], 'type' => 'BTREE'],
                        'idx_cibi_ext' => ['cols' => ['entity_type', 'external_source_id'], 'type' => 'BTREE'],
                    ],
                    'foreign_keys' => [
                        'fk_cibi_batch' => [
                            'column' => 'batch_id',
                            'referenced_table' => 'cm_import_batches',
                            'referenced_column' => 'id',
                            'delete_rule' => 'CASCADE',
                            'update_rule' => 'RESTRICT',
                        ],
                    ],
                ],
                'cm_deletion_snapshots' => [
                    'engine' => 'InnoDB',
                    'primary_key' => ['id'],
                    'columns' => [
                        'id' => ['column_type' => 'bigint(20) unsigned', 'nullable' => 'NO'],
                        'operation_id' => ['column_type' => 'char(36)', 'nullable' => 'NO'],
                        'idempotency_key' => ['column_type' => 'varchar(128)', 'nullable' => 'NO'],
                        'snapshot_schema' => ['column_type' => 'varchar(64)', 'nullable' => 'NO', 'default' => 'cm-import-v2-legacy-removal/v1'],
                        'operation_type' => ['column_type' => 'varchar(64)', 'nullable' => 'NO', 'default' => 'LEGACY_MEASURE_HARD_DELETE'],
                        'authorization_ref' => ['column_type' => 'varchar(64)', 'nullable' => 'NO'],
                        'record_count' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO'],
                        'snapshot_hash' => ['column_type' => 'char(64)', 'nullable' => 'YES'],
                        'ciphertext_sha256' => ['column_type' => 'char(64)', 'nullable' => 'YES'],
                        'external_artifact_path' => ['column_type' => 'varchar(500)', 'nullable' => 'YES'],
                        'encryption_status' => ['column_type' => "enum('PENDING','ENCRYPTED_VERIFIED','FAILED')", 'nullable' => 'NO', 'default' => 'PENDING'],
                        'artifact_encryption_alg' => ['column_type' => 'varchar(32)', 'nullable' => 'YES'],
                        'encryption_format_version' => ['column_type' => 'varchar(16)', 'nullable' => 'YES'],
                        'artifact_key_id' => ['column_type' => 'varchar(128)', 'nullable' => 'YES'],
                        'execution_status' => ['column_type' => "enum('PREPARING','SNAPSHOT_VERIFIED','DELETE_COMMITTED','VERIFIED','ABORTED','RECOVERY_REQUIRED','RECOVERED')", 'nullable' => 'NO', 'default' => 'PREPARING'],
                        'last_error' => ['column_type' => 'text', 'nullable' => 'YES'],
                        'initiated_by' => ['column_type' => 'int(10) unsigned', 'nullable' => 'NO'],
                        'verified_by' => ['column_type' => 'int(10) unsigned', 'nullable' => 'YES'],
                        'created_at' => ['column_type' => 'datetime', 'nullable' => 'NO'],
                        'updated_at' => ['column_type' => 'datetime', 'nullable' => 'YES'],
                        'completed_at' => ['column_type' => 'datetime', 'nullable' => 'YES'],
                    ],
                    'unique_indexes' => [
                        'uq_cds_operation' => ['cols' => ['operation_id'], 'type' => 'BTREE'],
                        'uq_cds_idempotency' => ['cols' => ['idempotency_key'], 'type' => 'BTREE'],
                        'uq_cds_hash' => ['cols' => ['snapshot_hash'], 'type' => 'BTREE'],
                        'uq_cds_ciphertext_hash' => ['cols' => ['ciphertext_sha256'], 'type' => 'BTREE'],
                    ],
                    'supporting_indexes' => [
                        'idx_cds_status' => ['cols' => ['execution_status', 'encryption_status', 'created_at'], 'type' => 'BTREE'],
                    ],
                    'foreign_keys' => [],
                ],
            ],
            'cross_table_generated_columns' => [
                'cm_control_measure_map' => [
                    'active_pair_key' => [
                        'column_type' => 'varchar(64)',
                        'generated_expression' => "case when `membership_status` = 'ACTIVE' then concat(`library_control_id`,':',`measure_id`) else NULL end",
                    ],
                ],
                'cm_control_family_map' => [
                    'active_pair_key' => [
                        'column_type' => 'varchar(64)',
                        'generated_expression' => "case when `membership_status` = 'ACTIVE' then concat(`family_id`,':',`enterprise_control_id`) else NULL end",
                    ],
                ],
            ],
        ];
    }
}
