<?php
/**
 * LT-VRM — Schema migrations
 *
 * database/schema.sql always holds the full current schema for fresh installs.
 * This file upgrades databases created by older versions, in place and
 * idempotently. The applied version is stored in settings.schema_version.
 *
 *   v1  Original release.
 *   v2  is_demo flag on footprint_findings and news_items (demo data no longer
 *       counts toward risk scores); intel_scans table records when each live
 *       scan last ran, so "scanned, nothing found" differs from "never scanned".
 *   v3  Inherent vs residual split: vendors.control_score holds the control
 *       rating; vendors.risk_score becomes the residual score. Scores are
 *       recomputed by the next recompute run (or on vendor view).
 *   v4  vendors.is_demo marks the bundled demo dataset so it can be removed or
 *       reloaded from Settings.
 */

const VA_SCHEMA_VERSION = 4;

/** Run pending migrations if the stored version is behind. Safe to call on every request. */
function va_migrate_if_needed(): void {
    try {
        $current = (int)setting('schema_version', '1');
    } catch (Throwable $e) {
        return; // not installed yet
    }
    if ($current >= VA_SCHEMA_VERSION) return;
    va_migrate(db(), $current);
}

function va_column_exists(PDO $pdo, string $table, string $column): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);
    return (int)$st->fetchColumn() > 0;
}

/** Apply every migration above $from. Uses the given PDO so the installer can call it too. */
function va_migrate(PDO $pdo, int $from = 1): void {
    if ($from < 2) {
        if (!va_column_exists($pdo, 'footprint_findings', 'is_demo')) {
            $pdo->exec('ALTER TABLE footprint_findings ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0 AFTER detail');
        }
        if (!va_column_exists($pdo, 'news_items', 'is_demo')) {
            $pdo->exec('ALTER TABLE news_items ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0 AFTER summary');
        }
        // Backfill rows written by the old demo generators (they were only marked in the text).
        $pdo->exec("UPDATE footprint_findings SET is_demo = 1 WHERE detail LIKE '[Demo]%'");
        $pdo->exec("UPDATE news_items SET is_demo = 1, source = 'Demo data' WHERE summary LIKE 'Demo-mode%'");
        $pdo->exec('CREATE TABLE IF NOT EXISTS intel_scans (
            vendor_id INT UNSIGNED NOT NULL,
            kind ENUM(\'breach\',\'footprint\',\'news\') NOT NULL,
            mode ENUM(\'live\',\'demo\') NOT NULL,
            scanned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (vendor_id, kind),
            CONSTRAINT fk_scan_vendor FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    if ($from < 3) {
        if (!va_column_exists($pdo, 'vendors', 'control_score')) {
            $pdo->exec('ALTER TABLE vendors ADD COLUMN control_score SMALLINT UNSIGNED DEFAULT NULL AFTER risk_score');
        }
    }

    if ($from < 4) {
        if (!va_column_exists($pdo, 'vendors', 'is_demo')) {
            $pdo->exec('ALTER TABLE vendors ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0 AFTER control_score');
            // Vendors from the bundled demo dataset all use reserved .example domains.
            $pdo->exec("UPDATE vendors SET is_demo = 1 WHERE domain LIKE '%.example'");
        }
    }

    $pdo->prepare('INSERT INTO settings (skey, svalue) VALUES (\'schema_version\', ?)
                   ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)')
        ->execute([(string)VA_SCHEMA_VERSION]);
}
