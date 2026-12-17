<?php
/**
 * LT-VRM — recompute every vendor's risk score.
 *
 *   php bin/recompute.php
 *
 * Scores change with time alone (assessments age, documents and contracts
 * expire), so run this daily: the Docker "scheduler" service does, and on
 * XAMPP you can add it to cron / Task Scheduler.
 */

require __DIR__ . '/_cli.php';

try {
    va_migrate_if_needed();
    cli_log('Recomputed ' . cli_recompute_all() . ' vendor scores.');
} catch (Throwable $e) {
    fwrite(STDERR, 'Recompute failed: ' . $e->getMessage() . "\n");
    exit(1);
}
