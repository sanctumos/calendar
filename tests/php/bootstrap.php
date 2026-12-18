<?php
require_once __DIR__ . '/../../vendor/autoload.php';

// vendor/ may be a symlink to a shared checkout whose PSR-4 map points at *its* tests dir;
// make sure test classes always load from this working tree.
spl_autoload_register(static function (string $class): void {
    $prefix = 'SanctumCalendar\\Tests\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
}, true, true);

// Isolated DB for in-process tests (set before config.php defines the constant).
$dir = sys_get_temp_dir() . '/sanctum-cal-tests-' . getmypid();
putenv('CALENDAR_DB_PATH=' . $dir . '/calendar.db');
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
