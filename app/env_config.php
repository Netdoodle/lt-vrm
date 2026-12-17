<?php
/**
 * LT-VRM — Configuration from environment variables (Docker / container installs).
 *
 * Used when config.php does not exist and VRM_DB_HOST is set. Secrets can be
 * passed as files (Docker secrets) via the *_FILE variants, which win over the
 * plain variables.
 */

if (!function_exists('vrm_env')) {
    function vrm_env(string $name, ?string $default = null): ?string {
        $file = getenv($name . '_FILE');
        if ($file !== false && $file !== '' && is_readable($file)) {
            return rtrim((string)file_get_contents($file), "\r\n");
        }
        $val = getenv($name);
        return ($val === false || $val === '') ? $default : $val;
    }
}

return [
    'db_host' => vrm_env('VRM_DB_HOST', '127.0.0.1'),
    'db_port' => (int)vrm_env('VRM_DB_PORT', '3306'),
    'db_name' => vrm_env('VRM_DB_NAME', 'lt_vrm'),
    'db_user' => vrm_env('VRM_DB_USER', 'lt_vrm'),
    'db_pass' => vrm_env('VRM_DB_PASSWORD', ''),
    'app_url' => rtrim(vrm_env('VRM_APP_URL', 'http://localhost:8080'), '/'),
    'debug'   => vrm_env('VRM_DEBUG', '0') === '1',
];
