#!/usr/bin/env bash
# Ручна перевірка API (з практикуму №6). Запуск: bash test_api.sh [базова_адреса]
# Кириличні тіла передаються через stdin: у Git Bash на Windows curl.exe
# отримує кирилицю з аргументів не в UTF-8.
# Приклад: bash test_api.sh http://localhost/php_labs/lab_6/api.php
API="${1:-http://localhost:8007/api.php}"

run() { echo; echo "### $1"; shift; curl -s -i "$@"; echo; }

run "GET список → 200"                 "$API?resource=plants"
run "GET фільтр needs_water=1 → 200"    "$API?resource=plants&needs_water=1"
run "GET один запис → 200"              "$API?resource=plants&id=1"
run "GET неіснуючий id → 404"           "$API?resource=plants&id=9999"
run "GET некоректний id → 400"          "$API?resource=plants&id=abc"
run "Невідомий ресурс → 404"            "$API?resource=cars"

run "POST створення (JSON) → 201" -X POST "$API?resource=plants" \
    -H 'Content-Type: application/json' \
    --data-binary @- <<< '{"name":"Кактус","watering_interval_days":14,"last_watered_at":"2026-12-01"}'
run "POST створення (форма) → 201" -X POST "$API?resource=plants" \
    --data-urlencode 'name@-' -d 'watering_interval_days=7' <<< 'Орхідея'
run "POST без обов'язкових полів → 400" -X POST "$API?resource=plants" \
    -H 'Content-Type: application/json' -d '{}'
run "POST некоректний інтервал → 400" -X POST "$API?resource=plants" \
    -H 'Content-Type: application/json' -d '{"name":"Х","watering_interval_days":0}'
run "POST битий JSON → 400" -X POST "$API?resource=plants" \
    -H 'Content-Type: application/json' -d '{name:'

run "POST action=water → 200"           -X POST "$API?resource=plants&action=water&id=1"
run "POST action=water, id у тілі → 200" -X POST "$API?resource=plants&action=water" \
    -H 'Content-Type: application/json' -d '{"id":2}'
run "POST action=water, нема id → 400"  -X POST "$API?resource=plants&action=water"
run "POST action=water, id=9999 → 404"  -X POST "$API?resource=plants&action=water&id=9999"
run "POST невідома action → 400"        -X POST "$API?resource=plants&action=fly&id=1"

run "DELETE → 405"                      -X DELETE "$API?resource=plants&id=1"
run "PUT → 405"                         -X PUT "$API?resource=plants"
run "POST на запис без action → 405"    -X POST "$API?resource=plants&id=1"
