<?php
declare(strict_types=1);

/*
 * ============================================================================
 *  Практикум №7 (варіант 18): API з практикуму №6 + профілювання й оптимізації.
 *  Звіт «до / після» з результатами вимірювань — у README.md.
 *
 *  Що змінилося порівняно з №6:
 *   - кожна відповідь має заголовки X-Exec-Time-Ms, X-Peak-Memory-MB,
 *     X-Query-Count (profiler.php) — час, пам'ять і кількість SQL-запитів;
 *   - кожна рослина в списку має поле same_interval_count — скільки рослин
 *     мають такий самий watering_interval_days. Оптимізовано: один
 *     GROUP BY-запит на весь список (1+1 запит); стара версія N+1 доступна
 *     параметром mode=naive, щоб відтворити вимірювання «до»;
 *   - новий фільтр interval=<N> (WHERE watering_interval_days = N) —
 *     використовує індекс idx_plants_watering_interval (indexes.sql);
 *   - needs_water=1 (needsWaterToday()) кешується на 60 с (cache.php),
 *     кеш скидається при створенні рослини та action=water.
 *     Заголовок X-Cache: HIT | MISS. У mode=naive кеш вимкнено.
 * ============================================================================
 *
 *  API «Догляд за рослинами» (практикум №6, варіант 18)
 *  Єдина точка входу: api.php. Маршрут визначається параметрами URL
 *  (resource, id, action) та HTTP-методом.
 * ============================================================================
 *
 *  Формат відповіді (завжди однаковий):
 *    успіх:   {"success": true,  "data": ...}
 *    помилка: {"success": false, "error": "опис", "fields": {"поле": "що не так"}}
 *             ("fields" є лише в помилках перевірки даних)
 *
 *  Ресурс plants: id, name, watering_interval_days, last_watered_at
 *  (+ обчислені поля next_watering_at, needs_water — лише для читання)
 *
 *  1) GET  api.php?resource=plants
 *       Список усіх рослин → 200.
 *       Необов'язкові фільтри: q=<частина назви>, needs_water=1, interval=<N>.
 *       Кожен запис також має same_interval_count (№7).
 *       Приклад: {"success":true,"data":[{"id":1,"name":"Монстера делікатесна",
 *                 "watering_interval_days":7,"last_watered_at":"2026-12-08",
 *                 "next_watering_at":"2026-12-15","needs_water":true}, ...]}
 *
 *  2) GET  api.php?resource=plants&id=<N>
 *       Один запис → 200; запису немає → 404; id не є додатним цілим → 400.
 *       Приклад: {"success":true,"data":{"id":1,"name":"Монстера делікатесна", ...}}
 *       Помилка: {"success":false,"error":"Рослину з id=99 не знайдено"}
 *
 *  3) POST api.php?resource=plants
 *       Створення запису. Тіло: JSON (Content-Type: application/json)
 *       або форма (application/x-www-form-urlencoded / multipart).
 *       Обов'язкові поля:
 *         name                   — рядок 1..100 символів
 *         watering_interval_days — ціле 1..365
 *       Необов'язкове:
 *         last_watered_at        — дата РРРР-ММ-ДД, не в майбутньому
 *                                  (за замовчуванням — сьогодні)
 *       Успіх → 201 + створений запис; некоректні/відсутні поля → 400.
 *       Помилка: {"success":false,"error":"Некоректні поля: name",
 *                 "fields":{"name":"Обов'язкове поле"}}
 *
 *  4) POST api.php?resource=plants&action=water&id=<N>
 *       Доменна дія: позначити рослину политою (last_watered_at = CURDATE()).
 *       id можна передати в URL або в тілі запиту.
 *       Успіх → 200 + оновлений запис; немає запису → 404; поганий id → 400.
 *
 *  Помилки маршрутизації:
 *    невідомий ресурс                              → 404
 *    метод, відмінний від GET/POST, для plants     → 405 (+ заголовок Allow)
 *    POST з id, але без action                     → 405 (+ заголовок Allow)
 *    невідома action                               → 400
 *    збій бази даних                               → 500
 * ============================================================================
 */

require_once __DIR__ . '/profiler.php';
require_once __DIR__ . '/cache.php';

header('Content-Type: application/json; charset=utf-8');

/** Час життя кешу needsWaterToday(), секунд. */
const NEEDS_WATER_CACHE_TTL = 60;

$method = $_SERVER['REQUEST_METHOD'];
// Беремо лише рядкові значення (захист від ?id[]=1 тощо)
$resource = is_string($_GET['resource'] ?? null) ? $_GET['resource'] : null;
$id = is_string($_GET['id'] ?? null) ? $_GET['id'] : null;
$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : null;

// ---------------------------------------------------------------------------
//  Допоміжні функції формату відповіді
// ---------------------------------------------------------------------------

/** Успішна відповідь: {"success": true, "data": ...} */
function respond(mixed $data, int $status = 200): never
{
    http_response_code($status);
    $json = json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
    Profiler::finish($_SERVER['REQUEST_METHOD'] . ' ' . ($_SERVER['QUERY_STRING'] ?? ''));
    echo $json;
    exit;
}

/** Помилка: {"success": false, "error": "...", "fields": {...}} */
function fail(string $message, int $status, array $fields = []): never
{
    http_response_code($status);
    $body = ['success' => false, 'error' => $message];
    if ($fields) {
        $body['fields'] = $fields;
    }
    Profiler::finish($_SERVER['REQUEST_METHOD'] . ' ' . ($_SERVER['QUERY_STRING'] ?? '') . " → $status");
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

/** 405 із заголовком Allow, що перелічує дозволені методи. */
function methodNotAllowed(array $allowed): never
{
    header('Allow: ' . implode(', ', $allowed));
    fail('Метод ' . $_SERVER['REQUEST_METHOD'] . ' не підтримується для цього ресурсу. Дозволено: '
        . implode(', ', $allowed), 405);
}

/** Дані запиту: JSON-тіло (php://input) або звичайна форма ($_POST). */
function requestData(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($contentType, 'application/json')) {
        $raw = file_get_contents('php://input');
        if (trim((string)$raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            fail('Тіло запиту не є коректним JSON-об\'єктом', 400);
        }
        return $data;
    }
    return $_POST;
}

/** Перевіряє id: додатне ціле, інакше 400. */
function parseId(mixed $value): int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        fail('Некоректне поле id: очікується додатне ціле число', 400, ['id' => 'Додатне ціле число']);
    }
    return $id;
}

/** Підключення до БД; при збої — JSON-помилка 500. */
function getPdo(): PDO
{
    try {
        return require __DIR__ . '/db.php';
    } catch (PDOException $e) {
        fail('Не вдалося підключитися до бази даних', 500);
    }
}

// ---------------------------------------------------------------------------
//  Робота з рослинами
// ---------------------------------------------------------------------------

const PLANT_COLUMNS = "id, name, watering_interval_days, last_watered_at,
    DATE_ADD(last_watered_at, INTERVAL watering_interval_days DAY) AS next_watering_at,
    DATE_ADD(last_watered_at, INTERVAL watering_interval_days DAY) <= CURDATE() AS needs_water";

/** Приводить рядок з БД до типів JSON (PDO віддає числа рядками). */
function formatPlant(array $row): array
{
    return [
        'id' => (int)$row['id'],
        'name' => $row['name'],
        'watering_interval_days' => (int)$row['watering_interval_days'],
        'last_watered_at' => $row['last_watered_at'],
        'next_watering_at' => $row['next_watering_at'],
        'needs_water' => (bool)$row['needs_water'],
    ];
}

/**
 * Додає кожній рослині same_interval_count — кількість рослин із таким самим
 * інтервалом поливу.
 *
 *  $naive = true  → «як було»: окремий COUNT(*) для КОЖНОЇ рослини (N+1 запит).
 *  $naive = false → один запит GROUP BY watering_interval_days на весь список (1+1).
 */
function attachIntervalCounts(PDO $pdo, array $plants, bool $naive): array
{
    if ($naive) {
        foreach ($plants as &$plant) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM plants WHERE watering_interval_days = :days');
            $stmt->execute([':days' => $plant['watering_interval_days']]);
            $plant['same_interval_count'] = (int)$stmt->fetchColumn();
        }
        unset($plant);
        return $plants;
    }

    if (!$plants) {
        return $plants;
    }
    $counts = $pdo->query(
        'SELECT watering_interval_days, COUNT(*) FROM plants GROUP BY watering_interval_days'
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($plants as &$plant) {
        $plant['same_interval_count'] = (int)($counts[$plant['watering_interval_days']] ?? 0);
    }
    unset($plant);
    return $plants;
}

/** Вибирає рослини з довільними умовами WHERE (без same_interval_count). */
function fetchPlants(PDO $pdo, array $where = [], array $params = []): array
{
    $sql = 'SELECT ' . PLANT_COLUMNS . ' FROM plants';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY id';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return array_map('formatPlant', $stmt->fetchAll());
}

const NEEDS_WATER_SQL = 'DATE_ADD(last_watered_at, INTERVAL watering_interval_days DAY) <= CURDATE()';

/** Ключ кешу містить дату: з настанням нового дня список «на сьогодні» інший. */
function needsWaterCacheKey(): string
{
    return 'needs_water_today_' . date('Y-m-d');
}

/**
 * needsWaterToday() — рослини, які сьогодні треба полити (разом із same_interval_count).
 * Кешується на NEEDS_WATER_CACHE_TTL секунд; у naive-режимі кеш не використовується.
 */
function needsWaterToday(PDO $pdo, bool $naive): array
{
    $compute = fn(): array => attachIntervalCounts($pdo, fetchPlants($pdo, [NEEDS_WATER_SQL]), $naive);
    if ($naive) {
        return $compute();
    }
    $value = cacheRemember(needsWaterCacheKey(), NEEDS_WATER_CACHE_TTL, $compute, $hit);
    header('X-Cache: ' . ($hit ? 'HIT' : 'MISS'));
    return $value;
}

/** Викликати після будь-якої зміни даних, щоб кеш не показував застарілий список. */
function invalidatePlantCaches(): void
{
    cacheForget(needsWaterCacheKey());
}

/** Повертає рослину за id або null. */
function findPlant(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT ' . PLANT_COLUMNS . ' FROM plants WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ? formatPlant($row) : null;
}

/** GET ?resource=plants[&q=...][&needs_water=1][&interval=N][&mode=naive] */
function listPlants(PDO $pdo, bool $naive): never
{
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    $onlyNeedsWater = ($_GET['needs_water'] ?? '') === '1';
    $interval = null;
    if (isset($_GET['interval'])) {
        $interval = filter_var($_GET['interval'], FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 365]]);
        if ($interval === false) {
            fail('Некоректний фільтр interval: ціле число від 1 до 365', 400, ['interval' => 'Ціле число від 1 до 365']);
        }
    }

    // Самий лише needs_water=1 — це needsWaterToday(), він кешується
    if ($onlyNeedsWater && $q === '' && $interval === null) {
        respond(needsWaterToday($pdo, $naive));
    }

    $where = [];
    $params = [];
    if ($q !== '') {
        $where[] = 'name LIKE :q';
        $params[':q'] = '%' . addcslashes($q, '%_\\') . '%';
    }
    if ($onlyNeedsWater) {
        $where[] = NEEDS_WATER_SQL;
    }
    if ($interval !== null) {
        $where[] = 'watering_interval_days = :interval';   // індекс idx_plants_watering_interval
        $params[':interval'] = $interval;
    }

    respond(attachIntervalCounts($pdo, fetchPlants($pdo, $where, $params), $naive));
}

/** GET ?resource=plants&id=N */
function getPlant(PDO $pdo, int $id, bool $naive): never
{
    $plant = findPlant($pdo, $id);
    if ($plant === null) {
        fail("Рослину з id=$id не знайдено", 404);
    }
    respond(attachIntervalCounts($pdo, [$plant], $naive)[0]);
}

/** POST ?resource=plants */
function createPlant(PDO $pdo): never
{
    $data = requestData();
    $errors = [];

    // name — обов'язкове
    $name = isset($data['name']) && is_scalar($data['name']) ? trim((string)$data['name']) : '';
    if (!array_key_exists('name', $data) || $name === '') {
        $errors['name'] = "Обов'язкове поле";
    } elseif (mb_strlen($name) > 100) {
        $errors['name'] = 'Не довше за 100 символів';
    }

    // watering_interval_days — обов'язкове
    $interval = null;
    if (!array_key_exists('watering_interval_days', $data) || $data['watering_interval_days'] === '') {
        $errors['watering_interval_days'] = "Обов'язкове поле";
    } else {
        $interval = filter_var($data['watering_interval_days'], FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 365]]);
        if ($interval === false) {
            $errors['watering_interval_days'] = 'Ціле число від 1 до 365';
        }
    }

    // last_watered_at — необов'язкове, за замовчуванням сьогодні
    $lastWatered = null;
    if (isset($data['last_watered_at']) && $data['last_watered_at'] !== '') {
        $lastWatered = is_string($data['last_watered_at']) ? $data['last_watered_at'] : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $lastWatered);
        if (!$date || $date->format('Y-m-d') !== $lastWatered) {
            $errors['last_watered_at'] = 'Дата у форматі РРРР-ММ-ДД';
        } elseif ($date > new DateTimeImmutable('today')) {
            $errors['last_watered_at'] = 'Дата поливу не може бути в майбутньому';
        }
    }

    if ($errors) {
        fail('Некоректні поля: ' . implode(', ', array_keys($errors)), 400, $errors);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO plants (name, watering_interval_days, last_watered_at)
         VALUES (:name, :interval, COALESCE(:last_watered, CURDATE()))'
    );
    $stmt->execute([
        ':name' => $name,
        ':interval' => $interval,
        ':last_watered' => $lastWatered,
    ]);

    $newId = (int)$pdo->lastInsertId();
    invalidatePlantCaches();
    header('Location: api.php?resource=plants&id=' . $newId);
    respond(findPlant($pdo, $newId), 201);
}

/** POST ?resource=plants&action=water&id=N — позначити рослину политою сьогодні. */
function waterPlant(PDO $pdo, ?string $idFromUrl): never
{
    $rawId = $idFromUrl ?? (requestData()['id'] ?? null);
    if ($rawId === null || $rawId === '') {
        fail("Не вказано id рослини (обов'язкове поле для action=water)", 400, ['id' => "Обов'язкове поле"]);
    }
    $id = parseId($rawId);

    if (findPlant($pdo, $id) === null) {
        fail("Рослину з id=$id не знайдено", 404);
    }

    $stmt = $pdo->prepare('UPDATE plants SET last_watered_at = CURDATE() WHERE id = :id');
    $stmt->execute([':id' => $id]);
    invalidatePlantCaches();

    respond(findPlant($pdo, $id));
}

// ---------------------------------------------------------------------------
//  Маршрутизація
// ---------------------------------------------------------------------------

if ($resource !== 'plants') {
    fail($resource === null
        ? "Не вказано параметр resource (доступний ресурс: plants)"
        : "Невідомий ресурс '$resource'", 404);
}

if ($method !== 'GET' && $method !== 'POST') {
    methodNotAllowed(['GET', 'POST']);
}

// Перевіряємо вхідні параметри до звернення до БД
$plantId = ($method === 'GET' && $id !== null) ? parseId($id) : null;
if ($method === 'POST' && $action === null && $id !== null) {
    // Створення відбувається лише на колекції; конкретний запис змінюється через action
    methodNotAllowed(['GET']);
}
if ($method === 'POST' && $action !== null && $action !== 'water') {
    fail("Невідома дія '$action' (доступна: water)", 400, ['action' => 'Допустиме значення: water']);
}

// mode=naive — стара (неоптимізована) поведінка для вимірювань «до»: N+1 і без кешу
$naive = ($_GET['mode'] ?? '') === 'naive';

// Крок 1: вимірюємо обробку запиту (підключення до БД + обробник);
// Profiler::finish() викликається в respond()/fail() перед виводом тіла.
Profiler::start();
$pdo = getPdo();

try {
    match (true) {
        $method === 'GET' && $plantId === null => listPlants($pdo, $naive),
        $method === 'GET'                      => getPlant($pdo, $plantId, $naive),
        $method === 'POST' && $action === null => createPlant($pdo),
        $action === 'water'                    => waterPlant($pdo, $id),
    };
} catch (PDOException $e) {
    fail('Помилка бази даних', 500);
}
