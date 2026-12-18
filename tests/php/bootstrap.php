<?php
require_once __DIR__ . '/../../vendor/autoload.php';

// Isolated DB for in-process tests (set before config.php defines the constant).
$dir = sys_get_temp_dir() . '/sanctum-cal-tests-' . getmypid();
putenv('CALENDAR_DB_PATH=' . $dir . '/calendar.db');
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
