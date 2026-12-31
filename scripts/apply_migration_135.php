#!/usr/bin/env php
<?php

/**
 * Apply/verify migration 135 — explicit Division (BLOCK) -> Center hierarchy.
 *
 * Usage:
 *   php scripts/apply_migration_135.php --dry-run
 *   php scripts/apply_migration_135.php --apply [--manifest=/path/to/manifest.json]
 *
 * Inside Docker:
 *   docker exec mbrisk-web php /var/www/simplerisk/scripts/apply_migration_135.php --dry-run
 *
 * Default is dry-run. Mapping is environment-specific and must be reviewed.
 * Never assume local IDs match production.
 */

declare(strict_types=1);

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Cannot resolve project root\n");
    exit(1);
}

chdir($root);
$_SERVER['DOCUMENT_ROOT'] = $root;

require_once $root . '/includes/config.php';
require_once $root . '/includes/functions.php';

$args = $argv ?? [];
$dryRun = !in_array('--apply', $args, true);
$apply = in_array('--apply', $args, true);
$sqlFile = $root . '/database/migrations/135_organization_hierarchy.sql';
$manifestFile = $root . '/database/migrations/135_organization_hierarchy_mapping.json';
$manifestProvided = false;

foreach ($args as $arg) {
    if (strpos($arg, '--manifest=') === 0) {
        $manifestFile = substr($arg, strlen('--manifest='));
        $manifestProvided = true;
    }
}

if ($apply && !$manifestProvided) {
    fwrite(STDERR, "Refusing to apply without an explicit --manifest=/path/to/mapping.json.\n"
        . "The bundled manifest is local test data and must not be assumed valid for production.\n");
    exit(1);
}

if (!is_readable($sqlFile)) {
    fwrite(STDERR, "Missing migration file: {$sqlFile}\n");
    exit(1);
}
if (!is_readable($manifestFile)) {
    fwrite(STDERR, "Missing mapping manifest: {$manifestFile}\n");
    exit(1);
}

$manifest = json_decode((string) file_get_contents($manifestFile), true);
if (!is_array($manifest) || empty($manifest['units']) || !is_array($manifest['units'])) {
    fwrite(STDERR, "Invalid mapping manifest: expected a non-empty 'units' array.\n");
    exit(1);
}

$db = db_open();

$columnExists = static function (PDO $db, string $table, string $column): bool {
    $stmt = $db->prepare('SHOW COLUMNS FROM `' . $table . '` LIKE :column');
    $stmt->execute([':column' => $column]);
    return (bool) $stmt->fetch(PDO::FETCH_ASSOC);
};

$foreignKeyExists = static function (PDO $db, string $table, string $constraint): bool {
    $stmt = $db->prepare("
        SELECT 1
        FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE()
          AND TABLE_NAME = :table
          AND CONSTRAINT_NAME = :constraint
          AND CONSTRAINT_TYPE = 'FOREIGN KEY'
        LIMIT 1
    ");
    $stmt->execute([':table' => $table, ':constraint' => $constraint]);
    return (bool) $stmt->fetchColumn();
};

$hasUnitType = $columnExists($db, 'centers', 'unit_type');
$hasParent = $columnExists($db, 'centers', 'parent_center_id');

if ($hasUnitType !== $hasParent) {
    fwrite(STDERR, "Migration 135 is partially applied: unit_type=" . ($hasUnitType ? 'yes' : 'no')
        . ", parent_center_id=" . ($hasParent ? 'yes' : 'no') . ". Manual review required.\n");
    db_close($db);
    exit(1);
}

$currentRows = $db->query("SELECT id, name, prefix FROM centers ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
$currentById = [];
foreach ($currentRows as $row) {
    $currentById[(int) $row['id']] = $row;
}

// Preflight manifest against actual Center identity.
$manifestIds = [];
$manifestBlocks = [];
$errors = [];
foreach ($manifest['units'] as $unit) {
    $id = isset($unit['id']) ? (int) $unit['id'] : 0;
    $name = trim((string) ($unit['name'] ?? ''));
    $prefix = trim((string) ($unit['prefix'] ?? ''));
    $unitType = strtoupper(trim((string) ($unit['unit_type'] ?? '')));
    $parentId = isset($unit['parent_center_id']) && $unit['parent_center_id'] !== null
        ? (int) $unit['parent_center_id']
        : 0;

    if ($id <= 0 || $name === '' || $unitType === '') {
        $errors[] = "Manifest entry is missing id/name/unit_type.";
        continue;
    }
    if (isset($manifestIds[$id])) {
        $errors[] = "Duplicate manifest Center ID {$id}.";
        continue;
    }
    $manifestIds[$id] = $unit;

    if (!isset($currentById[$id])) {
        $errors[] = "Center {$id} does not exist in the target database.";
        continue;
    }

    $actualName = trim((string) ($currentById[$id]['name'] ?? ''));
    $actualPrefix = trim((string) ($currentById[$id]['prefix'] ?? ''));
    if ($actualName !== $name) {
        $errors[] = "Center {$id} name mismatch: expected '{$name}', found '{$actualName}'.";
    }
    if ($actualPrefix !== $prefix) {
        $errors[] = "Center {$id} prefix mismatch: expected '{$prefix}', found '{$actualPrefix}'.";
    }

    if (!in_array($unitType, ['BLOCK', 'CENTER'], true)) {
        $errors[] = "Center {$id} has invalid unit_type '{$unitType}'.";
    }
    if ($unitType === 'BLOCK' && $parentId > 0) {
        $errors[] = "BLOCK {$id} must not have a parent.";
    }
    if ($unitType === 'BLOCK') {
        $manifestBlocks[$id] = true;
    }
    if ($parentId === $id) {
        $errors[] = "Center {$id} cannot be its own parent.";
    }
}

foreach ($manifest['units'] as $unit) {
    $id = isset($unit['id']) ? (int) $unit['id'] : 0;
    $parentId = isset($unit['parent_center_id']) && $unit['parent_center_id'] !== null
        ? (int) $unit['parent_center_id']
        : 0;
    $unitType = strtoupper(trim((string) ($unit['unit_type'] ?? '')));

    if ($parentId > 0) {
        if (!isset($manifestIds[$parentId])) {
            $errors[] = "Center {$id} parent {$parentId} is missing from the manifest.";
            continue;
        }
        $parentType = strtoupper(trim((string) ($manifestIds[$parentId]['unit_type'] ?? '')));
        if ($parentType !== 'BLOCK') {
            $errors[] = "Center {$id} parent {$parentId} is not a BLOCK in the manifest.";
        }
    }
}

if (empty($manifestBlocks)) {
    $errors[] = 'Manifest must contain at least one BLOCK.';
}

if (!empty($errors)) {
    fwrite(STDERR, "Migration 135 preflight failed:\n - " . implode("\n - ", $errors) . "\n");
    db_close($db);
    exit(1);
}

echo "Migration 135 preflight: PASS — " . count($manifest['units']) . " units, " . count($manifestBlocks) . " BLOCK(s)\n";

$schemaWillBeCreated = !$hasUnitType;
if ($schemaWillBeCreated) {
    if ($dryRun) {
        echo "DRY-RUN: would add centers.unit_type, centers.parent_center_id and idx_centers_parent\n";
        echo "DRY-RUN: would apply " . count($manifest['units']) . " mapping units and add fk_centers_parent\n";
        db_close($db);
        exit(0);
    } else {
        try {
            // MariaDB DDL implicitly commits; do not claim DDL atomicity.
            $db->exec((string) file_get_contents($sqlFile));
            echo "Migration 135: schema columns/index created\n";
        } catch (Throwable $e) {
            fwrite(STDERR, 'Migration 135 failed while creating schema: ' . $e->getMessage() . "\n");
            db_close($db);
            exit(1);
        }
    }
}

$mappingChanged = false;
foreach ($manifest['units'] as $unit) {
    $id = (int) $unit['id'];
    $unitType = strtoupper(trim((string) $unit['unit_type']));
    $parentId = isset($unit['parent_center_id']) && $unit['parent_center_id'] !== null
        ? (int) $unit['parent_center_id']
        : 0;

    if (!$hasUnitType && !$apply) {
        continue;
    }

    $stmt = $db->prepare("SELECT unit_type, parent_center_id FROM centers WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
        fwrite(STDERR, "Center {$id} disappeared during mapping.\n");
        db_close($db);
        exit(1);
    }

    $existingParent = !empty($existing['parent_center_id']) ? (int) $existing['parent_center_id'] : 0;
    if (($existing['unit_type'] ?? 'CENTER') !== $unitType || $existingParent !== $parentId) {
        $mappingChanged = true;
    }
}

if ($dryRun) {
    echo "DRY-RUN: mapping " . ($mappingChanged ? "differs from current values and would be updated" : "matches current values") . "\n";
    echo "DRY-RUN: fk_centers_parent " . ($foreignKeyExists($db, 'centers', 'fk_centers_parent') ? "already exists" : "would be added") . "\n";
    db_close($db);
    exit(0);
}

// Apply mapping in a DML transaction. DDL already committed separately.
try {
    $db->beginTransaction();
    foreach ($manifest['units'] as $unit) {
        $id = (int) $unit['id'];
        $unitType = strtoupper(trim((string) $unit['unit_type']));
        $parentId = isset($unit['parent_center_id']) && $unit['parent_center_id'] !== null
            ? (int) $unit['parent_center_id']
            : null;

        $stmt = $db->prepare("UPDATE centers SET unit_type = :unit_type, parent_center_id = :parent_id WHERE id = :id");
        $stmt->execute([
            ':unit_type' => $unitType,
            ':parent_id' => $parentId,
            ':id' => $id,
        ]);
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Migration 135 mapping failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

// Post-apply validation.
try {
    $invalidParentType = (int) $db->query("
        SELECT COUNT(*)
        FROM centers child
        INNER JOIN centers parent ON parent.id = child.parent_center_id
        WHERE child.parent_center_id IS NOT NULL
          AND parent.unit_type <> 'BLOCK'
    ")->fetchColumn();
    $selfParent = (int) $db->query("SELECT COUNT(*) FROM centers WHERE parent_center_id = id")->fetchColumn();
    $missingParent = (int) $db->query("
        SELECT COUNT(*) FROM centers child
        LEFT JOIN centers parent ON parent.id = child.parent_center_id
        WHERE child.parent_center_id IS NOT NULL AND parent.id IS NULL
    ")->fetchColumn();
    $blockWithParent = (int) $db->query("
        SELECT COUNT(*) FROM centers WHERE unit_type = 'BLOCK' AND parent_center_id IS NOT NULL
    ")->fetchColumn();
    $blockCount = (int) $db->query("SELECT COUNT(*) FROM centers WHERE unit_type = 'BLOCK'")->fetchColumn();

    if ($invalidParentType > 0 || $selfParent > 0 || $missingParent > 0 || $blockWithParent > 0 || $blockCount === 0) {
        throw new RuntimeException(
            "Hierarchy validation failed: invalid_parent_type={$invalidParentType}, "
            . "self_parent={$selfParent}, missing_parent={$missingParent}, "
            . "block_with_parent={$blockWithParent}, blocks={$blockCount}"
        );
    }

    if (!$foreignKeyExists($db, 'centers', 'fk_centers_parent')) {
        $db->exec("
            ALTER TABLE centers
                ADD CONSTRAINT fk_centers_parent
                FOREIGN KEY (parent_center_id) REFERENCES centers(id)
                ON DELETE RESTRICT ON UPDATE CASCADE
        ");
        echo "Migration 135: added fk_centers_parent\n";
    } else {
        echo "Migration 135: fk_centers_parent already present\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration 135 validation/FK failed: ' . $e->getMessage() . "\n");
    db_close($db);
    exit(1);
}

$counts = $db->query("
    SELECT
        COUNT(*) AS total,
        SUM(unit_type = 'BLOCK') AS blocks,
        SUM(unit_type = 'CENTER') AS centers_count,
        SUM(unit_type = 'CENTER' AND parent_center_id IS NULL) AS unresolved_centers
    FROM centers
")->fetch(PDO::FETCH_ASSOC);

echo "Migration 135 complete: centers={$counts['total']}, blocks={$counts['blocks']}, "
    . "centers_unit={$counts['centers_count']}, unresolved={$counts['unresolved_centers']}\n";

db_close($db);
exit(0);
