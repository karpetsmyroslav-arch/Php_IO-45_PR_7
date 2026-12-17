# Практична робота №7: оптимізація серверних скриптів

**Варіант 18:** каталог догляду за рослинами. API з практикуму №6 (`api.php?resource=plants`).

| Що | Варіант 18 | Де в коді |
|---|---|---|
| Навантаження | `GET api.php?resource=plants` | `listPlants()` |
| Індекс | `watering_interval_days` | `indexes.sql`, фільтр `interval=N` |
| N+1 | для кожної рослини окремий `COUNT(*)` рослин з тим самим інтервалом → один `GROUP BY watering_interval_days` | `attachIntervalCounts()` |
| Кеш | `needsWaterToday()`: рослини, які сьогодні треба полити (`needs_water=1`) | `needsWaterToday()`, `cache.php` |

## Файли

- `api.php`: API з №6 + поле `same_interval_count`, фільтр `interval`, кеш, режим `mode=naive`.
- `profiler.php`: `Profiler` (microtime / memory_get_peak_usage) і `CountingPDO` (лічильник SQL-запитів).
- `cache.php`: кеш із TTL: APCu, якщо є, інакше JSON-файли в `sys_get_temp_dir()`.
- `db.php`: підключення, повертає `CountingPDO`; хост береться зі змінних оточення.
- `schema.sql`, `seed.sql`: таблиця з №4–6 + 2000 згенерованих рослин (на 5 записах різниці не видно).
- `indexes.sql`: EXPLAIN до індексу → `CREATE INDEX` → EXPLAIN після.
- `bench.sh`: усі вимірювання (профіль + `ab` + EXPLAIN); результат прогону: `bench_results.txt`.
- `test_api.sh`: функціональні тести API з №6.
- `Dockerfile`, `docker-compose.yml`: MySQL 8.4 + PHP 8.3/Apache.

## Запуск

```bash
docker compose up -d --build        # API: http://localhost:8007/api.php?resource=plants
bash bench.sh                       # вимірювання «до / після»
bash test_api.sh                    # перевірка, що API працює як у №6
```

Без Docker (XAMPP): виконати `schema.sql`, `seed.sql`, `indexes.sql` у phpMyAdmin, далі
`xampp\apache\bin\ab.exe -n 200 -c 20 "http://localhost/lab_7/api.php?resource=plants"`.

Кожна відповідь API має заголовки профілювання (видно через `curl -i`); вони ж пишуться в `error_log`:

```
X-Exec-Time-Ms: 7.18          час обробки запиту (від підключення до БД до відповіді)
X-Peak-Memory-MB: 4.00        memory_get_peak_usage(true)
X-Peak-Memory-Used-MB: 2.35   memory_get_peak_usage(false)
X-Query-Count: 2              кількість SQL-запитів (query/exec/execute)
X-Cache: HIT | MISS           лише для needs_water=1
```

`mode=naive` вмикає стару поведінку (N+1, без кешу), щоб вимірювання «до» можна було
повторити на тому самому коді. Відповідь в обох режимах однакова: це перевірено через `diff`.

## Звіт «до / після»

Docker Desktop (Windows 11), 2005 рослин, `ab -n 200 -c 20`, Failed requests = 0 в усіх прогонах.
Час одного запиту виміряно на прогрітому запиті (заголовок `X-Exec-Time-Ms`).

### `GET ?resource=plants` (усі рослини)

| Етап | SQL-запитів | Час запиту | Пам'ять (true / used) | Requests per second | Time per request (mean) |
|---|---:|---:|---:|---:|---:|
| До: без індексу, N+1 | 2006 | 940.67 мс | 4.00 / 2.35 МБ | 5.12 | 3902.5 мс |
| + індекс (ще N+1) | 2006 | 488.93 мс | 4.00 / 2.35 МБ | 14.20 | 1408.0 мс |
| **Після: індекс + GROUP BY** | **2** | **7.18 мс** | 4.00 / 2.35 МБ | **478.01** | **41.8 мс** |

### `GET ?resource=plants&needs_water=1` (`needsWaterToday()`)

| Етап | SQL-запитів | Час запиту | Пам'ять (true / used) | Requests per second | Time per request (mean) |
|---|---:|---:|---:|---:|---:|
| До: без індексу, N+1, без кешу | 1204 | 722.29 мс | 4.00 / 1.60 МБ | 8.00 | 2499.3 мс |
| + індекс (ще N+1) | 1204 | 302.74 мс | 4.00 / 1.60 МБ | 24.13 | 829.0 мс |
| **Після: + GROUP BY + кеш (HIT)** | **0** | **4.08 мс** | 4.00 / 1.53 МБ | **1067.40** | **18.7 мс** |

**Чому така різниця:** раніше на кожну з 2005 рослин виконувався окремий запит `COUNT(*)`,
який без індексу ще й перебирав усю таблицю (~4 млн прочитаних рядків на один HTTP-запит).
Індекс зробив кожен такий запит дешевим (RPS ×2.8), але головний виграш дав перехід
з 2006 запитів на 2 (один `GROUP BY`): ще ×34, разом ×93. Кеш повністю прибрав звернення до БД для `needs_water=1`.
Пам'ять не змінилася: обсяг даних у відповіді той самий, а `memory_get_peak_usage(true)` округлює до блоків по 2 МБ.

### Індекс (крок 4): `EXPLAIN SELECT * FROM plants WHERE watering_interval_days = 7`

| | type | key | rows |
|---|---|---|---:|
| До індексу | `ALL` (повне сканування) | — | 2005 |
| Після `CREATE INDEX idx_plants_watering_interval` | `ref` | `idx_plants_watering_interval` | 68 |

`GROUP BY watering_interval_days` з кроку 5 після індексу читає лише індекс (`type=index`, `Using index`).
Після масової вставки потрібен `ANALYZE TABLE plants`, інакше оптимізатор бачить застарілу
статистику (5 рядків) і ігнорує індекс; `seed.sql` і `bench.sh` роблять це автоматично.

### Кеш (крок 6)

- TTL 60 с (`NEEDS_WATER_CACHE_TTL`); ключ містить дату, тож новий день дає новий список.
- Явна інвалідація: `POST` створення рослини і `action=water` викликають `invalidatePlantCaches()`.
  Перевірено: після `action=water` наступний `needs_water=1` повертає `X-Cache: MISS` з новими даними.
- Файл кешу пишеться у тимчасовий файл і атомарно перейменовується, тому під паралельним
  навантаженням ніхто не прочитає напівзаписаний JSON.
