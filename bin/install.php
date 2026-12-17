<?php
/**
 * LT-VRM — non-interactive installer for container installs.
 *
 *   php bin/install.php
 *
 * Idempotent: on an installed database it only applies pending migrations.
 * On an empty database it creates the schema, the first admin account and
 * the built-in templates, plus the demo dataset when VRM_DEMO_DATA=1.
 *
 * Environment (secrets may also be given as *_FILE):
 *   VRM_DB_HOST, VRM_DB_PORT, VRM_DB_NAME, VRM_DB_USER, VRM_DB_PASSWORD
 *   VRM_ADMIN_NAME, VRM_ADMIN_EMAIL, VRM_ADMIN_PASSWORD   (first install only)
 *   VRM_DEMO_DATA=1                                       (first install only)
 */

require __DIR__ . '/_cli.php';

// Wait for the database (the DB container may still be starting).
$pdo = null;
for ($i = 0; $i < 30; $i++) {
    try { $pdo = db(); break; } catch (PDOException $e) { sleep(2); }
}
if (!$pdo) {
    fwrite(STDERR, "Database not reachable after 60s.\n");
    exit(1);
}

$hasUsers = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
                              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'")->fetchColumn() > 0;

if ($hasUsers && (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
    $from = (int)($pdo->query("SELECT svalue FROM settings WHERE skey = 'schema_version'")->fetchColumn() ?: 1);
    if ($from < VA_SCHEMA_VERSION) {
        va_migrate($pdo, $from);
        cli_log('Migrated schema v' . $from . ' -> v' . VA_SCHEMA_VERSION . '; recomputed ' . cli_recompute_all() . ' vendor scores.');
    } else {
        cli_log('Already installed (schema v' . $from . ').');
    }
    exit(0);
}

$admName  = vrm_env('VRM_ADMIN_NAME', 'Administrator');
$admEmail = vrm_env('VRM_ADMIN_EMAIL', '');
$admPass  = vrm_env('VRM_ADMIN_PASSWORD', '');
if (!filter_var($admEmail, FILTER_VALIDATE_EMAIL) || strlen((string)$admPass) < 10) {
    fwrite(STDERR, "First install needs VRM_ADMIN_EMAIL (valid email) and VRM_ADMIN_PASSWORD (10+ characters).\n");
    exit(1);
}

$schema = (string)file_get_contents(dirname(__DIR__) . '/database/schema.sql');
foreach (array_filter(array_map('trim', preg_split('/;\s*[\r\n]+/', $schema))) as $stmt) {
    if ($stmt !== '' && stripos($stmt, 'SET NAMES') !== 0) $pdo->exec($stmt);
}
$pdo->prepare('INSERT INTO users (name, email, password_hash, role, status) VALUES (?,?,?,"admin","active")')
    ->execute([$admName, $admEmail, password_hash($admPass, PASSWORD_DEFAULT)]);

require dirname(__DIR__) . '/install/seed.php';
va_seed_core($pdo);
$demo = vrm_env('VRM_DEMO_DATA', '0') === '1';
if ($demo) va_seed_demo($pdo);
va_migrate($pdo, 1);
$n = cli_recompute_all();

cli_log('Installed. Admin account: ' . $admEmail . '. Demo data: ' . ($demo ? 'yes (' . $n . ' vendors scored)' : 'no') . '.');
