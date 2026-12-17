-- Практична №6 використовує ту саму БД і таблицю, що й практичні №4–5 (варіант 18).
-- Якщо БД practicum4 уже створена раніше, виконувати цей файл не обов'язково.
CREATE DATABASE IF NOT EXISTS practicum4 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE practicum4;
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS plants (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    watering_interval_days INT NOT NULL,
    last_watered_at DATE NOT NULL
);

-- Тестові дані (вставляються лише в порожню таблицю)
INSERT INTO plants (name, watering_interval_days, last_watered_at)
SELECT * FROM (
    SELECT 'Монстера делікатесна' AS name, 7 AS i, CURDATE() - INTERVAL 9 DAY AS d
    UNION ALL SELECT 'Фікус Бенджаміна', 5,  CURDATE() - INTERVAL 5 DAY
    UNION ALL SELECT 'Сансев''єрія',     21, CURDATE() - INTERVAL 3 DAY
    UNION ALL SELECT 'Спатифілум',       3,  CURDATE() - INTERVAL 1 DAY
    UNION ALL SELECT 'Алое вера',        14, CURDATE() - INTERVAL 20 DAY
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM plants);
