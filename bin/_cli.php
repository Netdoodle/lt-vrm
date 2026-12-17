<?php
/**
 * LT-VRM — shared bootstrap for command-line scripts (bin/*.php).
 * Loads configuration and the app's function libraries without starting a
 * web session. Never reachable over HTTP (bin/.htaccess denies it, and the
 * Docker image's Apache config blocks /bin).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
if (is_file($root . '/config.php')) {
    $GLOBALS['VA_CONFIG'] = require $root . '/config.php';
} elseif (getenv('VRM_DB_HOST') !== false) {
    $GLOBALS['VA_CONFIG'] = require $root . '/app/env_config.php';
} else {
    fwrite(STDERR, "No configuration: create config.php (run the web installer) or set VRM_DB_HOST.\n");
    exit(2);
}

date_default_timezone_set('UTC');
require $root . '/app/helpers.php';
require $root . '/app/risk.php';
require $root . '/app/connectors.php';
require $root . '/app/migrate.php';

function cli_log(string $msg): void {
    fwrite(STDOUT, '[' . gmdate('Y-m-d H:i:s') . '] ' . $msg . "\n");
}

/** Recompute every vendor's score; returns how many were updated. */
function cli_recompute_all(): int {
    $n = 0;
    foreach (rows('SELECT id FROM vendors ORDER BY id') as $v) {
        recompute_risk((int)$v['id']);
        $n++;
    }
    return $n;
}
