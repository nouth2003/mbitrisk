<?php

/* This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at http://mozilla.org/MPL/2.0/. */

declare(strict_types=1);

/**
 * VRM risk template categories (lookup table + add_remove_values admin UI).
 */

if (!function_exists('vrm_template_category_slug')) {
    function vrm_template_category_slug(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);

        return trim($slug, '-') !== '' ? trim($slug, '-') : 'category';
    }
}

if (!function_exists('vrm_retired_risk_template_category_names')) {
    /**
     * Legacy English ENUM categories — hidden from UI; not valid for new saves.
     *
     * @return list<string>
     */
    function vrm_retired_risk_template_category_names(): array
    {
        return ['Security', 'Compliance', 'Availability', 'Privacy', 'Operational'];
    }
}

if (!function_exists('vrm_is_retired_risk_template_category')) {
    function vrm_is_retired_risk_template_category(string $name): bool
    {
        return in_array(trim($name), vrm_retired_risk_template_category_names(), true);
    }
}

if (!function_exists('vrm_purge_retired_template_categories_from_lookup')) {
    function vrm_purge_retired_template_categories_from_lookup(): void
    {
        if (!function_exists('table_exists')) {
            require_once realpath(__DIR__ . '/../../includes/upgrade.php');
        }
        if (!table_exists('vrm_template_category')) {
            return;
        }

        try {
            $db = db_open();
            $placeholders = implode(',', array_fill(0, count(vrm_retired_risk_template_category_names()), '?'));
            $stmt = $db->prepare(
                "DELETE FROM `vrm_template_category` WHERE `name` IN ({$placeholders})"
            );
            $stmt->execute(vrm_retired_risk_template_category_names());
            db_close($db);
        } catch (Throwable $e) {
            if (isset($db)) {
                db_close($db);
            }
            error_log('vrm_purge_retired_template_categories_from_lookup: ' . $e->getMessage());
        }
    }
}

if (!function_exists('vrm_risk_template_categories_fallback')) {
    /**
     * @return list<array{value: string, label_key: string, desc_key: string, slug: string}>
     */
    function vrm_risk_template_categories_fallback(): array
    {
        return [
            ['value' => 'Financial', 'label_key' => 'VrmCatFinancial', 'desc_key' => 'VrmCatFinancialDesc', 'slug' => 'financial'],
            ['value' => 'Reputational', 'label_key' => 'VrmCatReputational', 'desc_key' => 'VrmCatReputationalDesc', 'slug' => 'reputational'],
        ];
    }
}

if (!function_exists('vrm_ensure_vendor_risk_template_category_column')) {
    /**
     * vendor_risk_templates.category was originally ENUM(English names only).
     * Configurable categories from vrm_template_category need VARCHAR storage.
     */
    function vrm_ensure_vendor_risk_template_category_column(): bool
    {
        static $done = false;
        if ($done) {
            return true;
        }

        if (!function_exists('table_exists')) {
            require_once realpath(__DIR__ . '/../../includes/upgrade.php');
        }
        if (!table_exists('vendor_risk_templates')) {
            return false;
        }

        try {
            $db = db_open();
            $stmt = $db->query("SHOW COLUMNS FROM `vendor_risk_templates` LIKE 'category'");
            $col = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            if (!$col) {
                db_close($db);

                return false;
            }
            $type = strtolower((string) ($col['Type'] ?? ''));
            if (str_starts_with($type, 'enum(')) {
                $alter = $db->prepare(
                    'ALTER TABLE `vendor_risk_templates` MODIFY COLUMN `category` VARCHAR(255) NOT NULL'
                );
                $alter->execute();
            }
            db_close($db);
            $done = true;

            return true;
        } catch (Throwable $e) {
            if (isset($db)) {
                db_close($db);
            }
            error_log('vrm_ensure_vendor_risk_template_category_column: ' . $e->getMessage());

            return false;
        }
    }
}

if (!function_exists('vrm_ensure_vendor_risk_template_extended_columns')) {
    /**
     * Optional template fields used by vendor_risk_templates UI/API.
     */
    function vrm_ensure_vendor_risk_template_extended_columns(): bool
    {
        static $done = false;
        if ($done) {
            return true;
        }

        if (!function_exists('table_exists')) {
            require_once realpath(__DIR__ . '/../../includes/upgrade.php');
        }
        if (!table_exists('vendor_risk_templates')) {
            return false;
        }

        $levelEnum = "ENUM('Very Low','Low','Medium','High','Very High') DEFAULT NULL";
        $columns = [
            'residual_impact' => $levelEnum,
            'residual_likelihood' => $levelEnum,
            'current_control_measure' => 'TEXT DEFAULT NULL',
            'additional_control_measure' => 'TEXT DEFAULT NULL',
            'implementation_time' => 'VARCHAR(255) DEFAULT NULL',
            'implementation_team_id' => 'INT(11) NOT NULL DEFAULT 0',
        ];

        try {
            $db = db_open();
            foreach ($columns as $column => $definition) {
                $stmt = $db->prepare(
                    'SHOW COLUMNS FROM `vendor_risk_templates` LIKE :col'
                );
                $stmt->execute([':col' => $column]);
                if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                    continue;
                }
                $safeCol = preg_replace('/[^a-z0-9_]/', '', $column);
                $db->exec(
                    "ALTER TABLE `vendor_risk_templates` ADD COLUMN `{$safeCol}` {$definition}"
                );
            }
            db_close($db);
            $done = true;

            return true;
        } catch (Throwable $e) {
            if (isset($db)) {
                db_close($db);
            }
            error_log('vrm_ensure_vendor_risk_template_extended_columns: ' . $e->getMessage());

            return false;
        }
    }
}

if (!function_exists('vrm_ensure_vendor_risk_templates_schema')) {
    function vrm_ensure_vendor_risk_templates_schema(): bool
    {
        vrm_ensure_vendor_risk_template_category_column();
        vrm_ensure_vendor_risk_template_extended_columns();

        return true;
    }
}

if (!function_exists('vrm_ensure_template_category_table')) {
    function vrm_ensure_template_category_table(): bool
    {
        if (!function_exists('table_exists')) {
            require_once realpath(__DIR__ . '/../../includes/upgrade.php');
        }

        vrm_ensure_vendor_risk_templates_schema();

        if (table_exists('vrm_template_category')) {
            vrm_purge_retired_template_categories_from_lookup();

            return true;
        }

        try {
            $db = db_open();
            $stmt = $db->prepare(
                'CREATE TABLE `vrm_template_category` (
                    `value` INT(11) NOT NULL AUTO_INCREMENT,
                    `name` VARCHAR(100) NOT NULL,
                    PRIMARY KEY (`value`),
                    UNIQUE KEY `uq_vrm_template_category_name` (`name`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8'
            );
            $stmt->execute();

            foreach (vrm_risk_template_categories_fallback() as $row) {
                $seed = $db->prepare('INSERT IGNORE INTO `vrm_template_category` (`name`) VALUES (:name)');
                $seed->execute([':name' => $row['value']]);
            }

            db_close($db);

            return true;
        } catch (Throwable $e) {
            if (isset($db)) {
                db_close($db);
            }
            error_log('vrm_ensure_template_category_table: ' . $e->getMessage());

            return false;
        }
    }
}

if (!function_exists('vrm_load_template_categories_from_db')) {
    /**
     * @return list<array{value: string, label_key: string, desc_key: string, slug: string}>
     */
    function vrm_load_template_categories_from_db(): array
    {
        if (!vrm_ensure_template_category_table()) {
            return [];
        }

        try {
            $db = db_open();
            $stmt = $db->query('SELECT `name` FROM `vrm_template_category` ORDER BY `name` ASC');
            $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            db_close($db);
        } catch (Throwable $e) {
            if (isset($db)) {
                db_close($db);
            }

            return [];
        }

        if ($rows === []) {
            return [];
        }

        $fallbackByValue = [];
        foreach (vrm_risk_template_categories_fallback() as $fb) {
            $fallbackByValue[$fb['value']] = $fb;
        }

        $out = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '' || vrm_is_retired_risk_template_category($name)) {
                continue;
            }
            if (isset($fallbackByValue[$name])) {
                $out[] = $fallbackByValue[$name];
            } else {
                $out[] = [
                    'value' => $name,
                    'label_key' => '',
                    'desc_key' => '',
                    'slug' => vrm_template_category_slug($name),
                ];
            }
        }

        return $out;
    }
}

if (!function_exists('vrm_risk_template_category_names_in_use')) {
    /**
     * Distinct category strings stored on existing templates (legacy + current).
     *
     * @return list<string>
     */
    function vrm_risk_template_category_names_in_use(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $cache = [];
        if (!function_exists('table_exists')) {
            require_once realpath(__DIR__ . '/../../includes/upgrade.php');
        }
        if (!table_exists('vendor_risk_templates')) {
            return $cache;
        }

        try {
            $db = db_open();
            $stmt = $db->query(
                "SELECT DISTINCT `category` FROM `vendor_risk_templates`
                 WHERE `category` IS NOT NULL AND TRIM(`category`) <> ''"
            );
            if ($stmt) {
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $name = trim((string) ($row['category'] ?? ''));
                    if ($name !== '') {
                        $cache[] = $name;
                    }
                }
            }
            db_close($db);
        } catch (Throwable $e) {
            if (isset($db)) {
                db_close($db);
            }
            error_log('vrm_risk_template_category_names_in_use: ' . $e->getMessage());
        }

        return $cache;
    }
}

if (!function_exists('vrm_risk_template_categories_list')) {
    /**
     * Lookup categories plus any values still referenced by templates (for edit/save).
     *
     * @return list<array{value: string, label_key: string, desc_key: string, slug: string}>
     */
    function vrm_risk_template_categories_list(): array
    {
        $fromDb = vrm_load_template_categories_from_db();
        $cats = $fromDb !== [] ? $fromDb : vrm_risk_template_categories_fallback();

        $byValue = [];
        foreach ($cats as $row) {
            $byValue[(string) $row['value']] = $row;
        }

        foreach (vrm_risk_template_category_names_in_use() as $name) {
            if (vrm_is_retired_risk_template_category($name) || isset($byValue[$name])) {
                continue;
            }
            $byValue[$name] = [
                'value' => $name,
                'label_key' => '',
                'desc_key' => '',
                'slug' => vrm_template_category_slug($name),
            ];
        }

        return array_values(array_filter(
            $byValue,
            static fn(array $row): bool => !vrm_is_retired_risk_template_category((string) ($row['value'] ?? ''))
        ));
    }
}

if (!function_exists('vrm_risk_template_category_names')) {
    /**
     * @return list<string>
     */
    function vrm_risk_template_category_names(): array
    {
        return array_values(array_map(
            static fn(array $c): string => (string) $c['value'],
            vrm_risk_template_categories_list()
        ));
    }
}

if (!function_exists('vrm_is_valid_risk_template_category')) {
    function vrm_is_valid_risk_template_category(string $category): bool
    {
        $category = trim($category);
        if ($category === '') {
            return false;
        }

        return in_array($category, vrm_risk_template_category_names(), true);
    }
}
