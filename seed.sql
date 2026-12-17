-- Практикум №7: тестові дані для навантаження.
-- На 5 рослинах різницю не видно, тому додаємо ще 2000 згенерованих записів
-- (інтервали поливу 1..30 днів → ~67 рослин на кожен інтервал).
-- Виконувати ПІСЛЯ schema.sql. Повторний запуск додасть ще 2000 записів.
USE practicum4;
SET NAMES utf8mb4;

SET SESSION cte_max_recursion_depth = 10000;

INSERT INTO plants (name, watering_interval_days, last_watered_at)
WITH RECURSIVE seq (n) AS (
    SELECT 1
    UNION ALL
    SELECT n + 1 FROM seq WHERE n < 2000
)
SELECT
    CONCAT(ELT(1 + n % 8, 'Монстера', 'Фікус', 'Сансев''єрія', 'Спатифілум',
                          'Алое', 'Заміокулькас', 'Хлорофітум', 'Кактус'), ' #', n),
    1 + (n * 7) % 30,
    CURDATE() - INTERVAL ((n * 13) % 40) DAY
FROM seq;

-- Оновити статистику, інакше EXPLAIN/оптимізатор вважатимуть, що в таблиці ~5 рядків
ANALYZE TABLE plants;
