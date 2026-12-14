<?php
declare(strict_types=1);

/** Settings of the XAMPP MariaDB server. */
function db_settings(): array
{
    static $settings = null;
    if ($settings === null) {
        $settings = require __DIR__ . '/../db/settings.php';
    }
    return $settings;
}

/** One shared connection for the whole request. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $s = db_settings();
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $s['host'],
        (int)$s['port'],
        $s['name']
    );

    try {
        $pdo = new PDO($dsn, (string)$s['user'], (string)$s['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (PDOException $e) {
        throw new RuntimeException(
            'The kiosk cannot reach the database. Start MySQL in XAMPP and try again.',
            0,
            $e
        );
    }

    return $pdo;
}

/** Now, or a given ISO time, as a UTC database time. */
function db_time(?string $iso = null): string
{
    $t = $iso === null ? time() : strtotime($iso);
    if ($t === false) {
        $t = time();
    }
    return gmdate('Y-m-d H:i:s', $t);
}
