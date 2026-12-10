#!/usr/bin/env bash
# Демонстрация vestnikDeadlines. Запуск из корня репозитория:
#   bash plugins/generic/vestnikDeadlines/tests/demo.sh
set -u
cd "$(dirname "$0")/../../../.." || exit 1

MP=http://127.0.0.1:8025/api/v1/messages
DEMO=/var/www/html/plugins/generic/vestnikDeadlines/tests/demo_scenario.php

say()  { printf '\n\033[1m== %s ==\033[0m\n' "$*"; }
note() { printf '   %s\n' "$*"; }
pause() { printf '\n   [Enter — дальше] '; read -r _; }
clear_mp() { curl -s -X DELETE "$MP" >/dev/null; }
mp() {
  curl -s "$MP" | python3 -c "
import sys, json
d = json.load(sys.stdin); print('   Писем в Mailpit:', d['total'])
for m in sorted(d['messages'], key=lambda m: m['Created']):
    print('   ', m['Created'][11:19], m['To'][0]['Address'], '|', m['Subject'])"
}
check() {
  local got
  got=$(curl -s "$MP" | python3 -c "import sys,json; print(json.load(sys.stdin)['total'])")
  if [ "$got" = "$1" ]; then printf '   ✔ писем: %s, как и ожидалось\n' "$got"
  else printf '   ✘ писем: %s, ожидалось %s\n' "$got" "$1"; fi
}
scenario() {  # без пауз: $1 = review_id, $2 = сценарий
  docker compose exec -T -e REVIEW_ID="$1" -e SCENARIO="$2" ojs \
    php -d error_reporting=8191 "$DEMO" </dev/null 2>&1 | grep -v Deprecated
}
sql() { docker compose exec -T db sh -c "mariadb -u\"\$MARIADB_USER\" -p\"\$MARIADB_PASSWORD\" \"\$MARIADB_DATABASE\" -e \"$1\"" </dev/null; }

if ! docker compose exec -T ojs grep -q '^smtp_server = "mailpit"' /var/www/html/config.inc.php </dev/null; then
  echo "Почта не в режиме Mailpit (письма могут уйти наружу). Выполни: sh start.sh"; exit 1
fi
clear_mp

say "Что мы показываем"
note "Плагин контролирует срок рецензирования от даты назначения рецензента:"
note "  +7 дней  — 1-е напоминание;  +14 дней — 2-е напоминание;"
note "  +21 день — снятие рецензента, письма ему и редактору."
note "Если рецензент ответил, отказался, сдал рецензию или назначение отменено — письма прекращаются."
note "Время в показе подменяется (Clock), ответы рецензента выставляются правкой БД."
pause

say "1. Плагин подключён к планировщику OJS"
docker compose exec -T ojs php /var/www/html/lib/pkp/tools/scheduler.php list </dev/null 2>&1 | grep -i vestnik
note "Задача идёт раз в час. Состояние хранится в таблице, уникальной по review_id (защита от дублей):"
sql "SHOW INDEX FROM vestnik_deadline_states;" | cut -f3,5
pause

say "2. Цепочка 7/14/21 для первого рецензента (по шагам)"
note "После каждого шага обнови Mailpit в браузере: http://127.0.0.1:8025"
note "Ожидаем: +7 одно письмо, +10 ничего нового, +14 второе письмо, +21 снятие."
docker compose exec -e REVIEW_ID=1 -e SCENARIO=chain -e PAUSE=1 ojs php -d error_reporting=8191 "$DEMO"
mp
check 4
note "Рецензенту: 2 напоминания и письмо о снятии. Редактору: уведомление о снятии."
pause

say "3. Второй рецензент — то же самое независимо от первого"
scenario 2 chain
mp
check 8
pause

say "4. Остановка цепочки: рецензент подтвердил участие"
note "Первое напоминание уходит на +7, на +9 рецензент подтверждает. После этого писем быть не должно."
clear_mp
scenario 1 confirmed
mp
check 1
pause

say "5. Остановка цепочки: назначение отменено"
clear_mp
scenario 2 cancelled
mp
check 1
note "Так же ведут себя отказ рецензента (declined) и сданная рецензия (completed)."
pause

say "6. Состояние после показа"
note "Тестовые данные откатываются: в журнале нет лишних записей, назначения как были."
sql "SELECT COUNT(*) AS email_log_rows FROM email_log; SELECT COUNT(*) AS states FROM vestnik_deadline_states; SELECT review_id, date_notified, date_confirmed, declined, cancelled, date_completed FROM review_assignments;"

say "Что показано и что нет"
note "Реально: код плагина, шаблоны писем OJS, отправка по SMTP в Mailpit, записи в БД, снятие назначения."
note "Симулировано: время (Clock) и ответ рецензента (правка БД)."
note "Не показано: запуск по расписанию (cron в образе не настроен), действия рецензента в интерфейсе OJS."
