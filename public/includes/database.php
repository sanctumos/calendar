<?php
// Sanctum Calendar - SQLite connection + schema.

require_once __DIR__ . '/config.php';

function calGetDb(): PDO
{
    if (isset($GLOBALS['__cal_db']) && $GLOBALS['__cal_db'] instanceof PDO) {
        return $GLOBALS['__cal_db'];
    }
    $dir = dirname(CALENDAR_DB_PATH);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $db = new PDO('sqlite:' . CALENDAR_DB_PATH);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA foreign_keys = ON');
    calEnsureSchema($db);
    return $GLOBALS['__cal_db'] = $db;
}

function calResetDb(): void
{
    unset($GLOBALS['__cal_db']);
}

function calEnsureSchema(PDO $db): void
{
    $file = CALENDAR_MIGRATIONS_DIR . '/001_initial.sql';
    $sql = is_file($file) ? file_get_contents($file) : false;
    if ($sql === false) {
        throw new RuntimeException('Migration file missing: ' . $file);
    }
    $db->exec($sql);
}
