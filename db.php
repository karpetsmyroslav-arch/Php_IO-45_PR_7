<?php
declare(strict_types=1);

/**
 * Підключення до БД (та сама БД practicum4, що й у практикумах №4–6).
 * Повертає CountingPDO (profiler.php) — PDO, що рахує SQL-запити.
 * Хост/користувача можна перевизначити змінними оточення (так працює docker-compose.yml);
 * без них — локальний MySQL (XAMPP): root без пароля.
 */
require_once __DIR__ . '/profiler.php';

$host = getenv('DB_HOST') ?: 'localhost';
$dsn = "mysql:host=$host;dbname=practicum4;charset=utf8mb4";
$user = getenv('DB_USER') ?: 'root';
$password = getenv('DB_PASSWORD') ?: '';

return new CountingPDO($dsn, $user, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
