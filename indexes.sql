-- Практикум №7, крок 4: індекс на стовпець фільтрації (варіант 18).
-- Порядок: EXPLAIN до → CREATE INDEX → EXPLAIN після.
-- Якщо індекс уже є, спершу: DROP INDEX idx_plants_watering_interval ON plants;
USE practicum4;
SET NAMES utf8mb4;

-- До індексу: type=ALL, rows≈<усі рядки таблиці>
EXPLAIN SELECT * FROM plants WHERE watering_interval_days = 7;
EXPLAIN SELECT COUNT(*) FROM plants WHERE watering_interval_days = 7;

CREATE INDEX idx_plants_watering_interval ON plants (watering_interval_days);

-- Після індексу: type=ref, rows≈<кількість рослин з цим інтервалом>
EXPLAIN SELECT * FROM plants WHERE watering_interval_days = 7;
EXPLAIN SELECT COUNT(*) FROM plants WHERE watering_interval_days = 7;
-- GROUP BY із кроку 5 теж читає лише індекс (type=index, Extra=Using index)
EXPLAIN SELECT watering_interval_days, COUNT(*) FROM plants GROUP BY watering_interval_days;
