#!/usr/bin/env bash
# Практикум №7: вимірювання «до / після» (кроки 1–3 і 7).
# Потрібен запущений `docker compose up -d --build` у цій теці.
#
# Для кожного етапу й ендпоінта:
#   - профіль одного (прогрітого) запиту: заголовки X-Exec-Time-Ms, X-Peak-Memory-MB, X-Query-Count;
#   - ab -n 200 -c 20 → Requests per second, Time per request (mean), Failed requests.
# Етапи:
#   1) до        — без індексу, mode=naive (N+1, без кешу)
#   2) +індекс   — з індексом, mode=naive
#   3) після     — з індексом, GROUP BY замість N+1, кеш needsWaterToday()
#
# XAMPP без Docker: ab.exe -n 200 -c 20 "http://localhost/lab_7/api.php?resource=plants"
set -euo pipefail
cd "$(dirname "$0")"

N="${N:-200}"
C="${C:-20}"
HOST_URL="http://localhost:8007/api.php"   # з хоста (curl)
NET_URL="http://web/api.php"               # з контейнера ab

sql() { docker compose exec -T db mysql -N practicum4 -e "$1"; }
explain() { docker compose exec -T db mysql -t practicum4 -e "EXPLAIN $1" | sed "s/^/    /"; }
drop_index()   { sql "DROP INDEX idx_plants_watering_interval ON plants" 2>/dev/null || true; }
create_index() { drop_index; sql "CREATE INDEX idx_plants_watering_interval ON plants (watering_interval_days)"; sql "ANALYZE TABLE plants" >/dev/null; }

profile() {   # $1 = query string
    curl -s -o /dev/null "$HOST_URL?$1"   # прогрів (і наповнення кешу)
    curl -s -o /dev/null -D - "$HOST_URL?$1" \
        | grep -iE '^x-(exec|peak-memory|query|cache)' | tr -d '\r' | sed 's/^/    /'
}

load() {      # $1 = query string
    MSYS_NO_PATHCONV=1 docker run --rm --network lab7_default httpd:2.4-alpine \
        ab -q -s 300 -n "$N" -c "$C" "$NET_URL?$1" \
        | grep -E 'Requests per second|Time per request|Failed requests|Non-2xx' | sed 's/^/    /'
}

run_stage() { # $1 = назва, $2 = mode-параметр
    echo "================ $1 ================"
    for q in "resource=plants" "resource=plants&needs_water=1"; do
        echo "  GET ?$q$2"
        profile "$q$2"
        load "$q$2"
    done
}

sql "ANALYZE TABLE plants" >/dev/null
echo "Рослин у таблиці: $(sql 'SELECT COUNT(*) FROM plants')"

drop_index
run_stage "1) ДО: без індексу, N+1, без кешу" "&mode=naive"

create_index
run_stage "2) + індекс, ще N+1, без кешу" "&mode=naive"

run_stage "3) ПІСЛЯ: індекс + GROUP BY + кеш" ""

echo "================ EXPLAIN до / після індексу ================"
drop_index
echo "  без індексу:"; explain "SELECT * FROM plants WHERE watering_interval_days = 7"
create_index
echo "  з індексом:";  explain "SELECT * FROM plants WHERE watering_interval_days = 7"
echo "  GROUP BY (крок 5) з індексом:"; explain "SELECT watering_interval_days, COUNT(*) FROM plants GROUP BY watering_interval_days"
