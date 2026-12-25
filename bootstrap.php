<?php
declare(strict_types=1);
// The common entry point serializes code/database replacement against all CMS requests.
if (is_dir(__DIR__.'/storage') && !isset($GLOBALS['dendrila_update_lock'])) {
    $lock = @fopen(__DIR__.'/storage/update.lock', 'c');
    if (!$lock || !flock($lock, LOCK_SH | LOCK_NB)
        || (is_file(__DIR__.'/storage/update-maintenance.json') && !defined('DENDRILA_UPDATE_RECOVERY'))) {
        if (PHP_SAPI === 'cli') { fwrite(STDERR, "Dendrila en maintenance.\n"); exit(75); }
        http_response_code(503); header('Retry-After: 60'); exit('Dendrila est momentanément en maintenance.');
    }
    $GLOBALS['dendrila_update_lock'] = $lock;
}
require_once __DIR__.'/vendor/autoload.php';
$configPath = getenv('DENDRILA_CONFIG') ?: __DIR__.'/config/local.php';
if (is_file($configPath)) {
    $settings = require $configPath;
    if (!is_array($settings)) throw new RuntimeException('Invalid private configuration.');
    foreach ($settings as $key => $value) {
        if (is_string($key) && preg_match('/^[A-Z][A-Z0-9_]+$/D', $key) && is_scalar($value) && getenv($key) === false) {
            putenv($key.'='.(string)$value);
        }
    }
}
