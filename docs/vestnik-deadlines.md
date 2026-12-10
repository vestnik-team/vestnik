# Плагин vestnikDeadlines: состояние, запуск и проверка

Автор: @rend_3
Ветка: `feat/vestnik-deadlines-chain-7-14-21`
Окружение: OJS 3.5.0-5, Docker Compose (OJS + MariaDB 10.11 + Mailpit)
Путь плагина: `plugins/generic/vestnikDeadlines/`

## 1. Назначение

Плагин контролирует сроки рецензирования в журнале «Вестник НГУ». Отсчёт ведётся от даты уведомления рецензента (`date_notified`), а если её нет, от даты назначения (`date_assigned`) в таблице `review_assignments`.

| Этап | Срок | Действие |
|---|---|---|
| 1 | +7 дней | Первое автоматическое напоминание рецензенту (`ReviewRemindAuto`), `last_sent_stage = 1` |
| 2 | +14 дней | Второе напоминание, `last_sent_stage = 2` |
| 3 | +21 день | Снятие рецензента, письмо рецензенту (`ReviewerUnassign`), уведомление редакторам, запись в `event_log`, `last_sent_stage = 3` |

Промежуточные дни (например, +10) ничего не отправляют и не двигают этап.

### Стоп-условия

Цепочка останавливается (`stopped_reason = 'responded_or_cancelled'`), и письма больше не уходят, если рецензент:

- подтвердил участие (`date_confirmed`);
- отказался (`declined`);
- сдал рецензию (`date_completed`);
- назначение отменено (`cancelled`).

Если назначение удалено, записывается `stopped_reason = 'assignment_deleted'`.

## 2. Состав плагина

| Файл | Назначение |
|---|---|
| `VestnikDeadlinesPlugin.php` | Точка входа generic-плагина, миграция таблицы состояний, регистрация задачи в планировщике (раз в час, без наложения запусков) |
| `classes/tasks/ReviewDeadlineChainTask.php` | Задача планировщика: обходит журналы, где плагин включён, и передаёт назначения в сервис |
| `classes/ReviewerChainService.php` | Вся логика цепочки: стоп-условия, этапы, письма, снятие назначения, запись события |
| `classes/Clock.php` | Источник «текущего времени», подменяется в тестах |
| `classes/DeadlineSettings.php` | Пороги этапов (7 / 14 / 21 день) |
| `locale/en`, `locale/ru` | Строки интерфейса (название и описание плагина, название задачи) |
| `tests/run_chain.php` | Интеграционный прогон цепочки с подменой времени |
| `tests/demo_scenario.php` | Сценарии показа: цепочка и остановка по подтверждению, отказу, отмене, сдаче |
| `tests/demo.sh` | Пошаговый показ для куратора (если файл есть в ветке) |

Таблица состояний `vestnik_deadline_states` создаётся миграцией плагина:

| Поле | Смысл |
|---|---|
| `state_id` | первичный ключ |
| `review_id` | назначение, уникальный индекс `vestnik_deadline_states_review_id_idx` |
| `submission_id`, `context_id` | статья и журнал |
| `last_sent_stage` | последний отработанный этап (0–3) |
| `stopped_reason` | причина остановки или `NULL` |
| `updated_at` | время обновления |

## 3. Как работает логика

1. Для каждого назначения берётся блокировка по `review_id`, чтобы два запуска не обработали одно назначение одновременно.
2. Проверяются стоп-условия. Если сработало, пишется причина остановки и больше ничего не происходит.
3. Считается число полных дней с даты отсчёта по `Clock`.
4. Читается `last_sent_stage` из таблицы состояний. Если этап уже отработан, действий нет, поэтому повторные запуски планировщика не дублируют письма.
5. По порогам выполняется нужный этап и сразу записывается новый `last_sent_stage`.
6. Если рецензент уже подтверждал участие, при снятии назначение помечается отменённым, а не удаляется. В тестах эта ветка не запускалась.

### Письма

Тексты не хранятся в плагине. Используются стандартные шаблоны OJS: `REVIEW_REMIND_AUTO` и `REVIEWER_UNASSIGN`. Их можно менять в интерфейсе OJS (Настройки журнала → Рабочий процесс → Письма). Плагин подставляет данные назначения и отправляет письмо через обычный почтовый транспорт OJS. Письма записываются в историю статьи (`email_log`).

Получатели уведомления о снятии: пользователи с ролью менеджера или помощника редактора, назначенные на статью. Если таких нет, менеджеры журнала. Сам рецензент исключается.

## 4. Что готово и проверено

Проверено на стенде с Mailpit, на двух назначениях (`review_id=1` и `review_id=2`):

- этапы +7, +10, +14, +21 дают ожидаемые этапы и ровно 4 письма на рецензента: 2 напоминания, письмо о снятии, уведомление редактору (редактору отдельно);
- остановка при подтверждении, отказе, отмене и сданной рецензии: после первого напоминания писем больше нет, назначение остаётся;
- снятие на +21 день удаляет назначение (подтверждено запросом к БД) и пишет `log.review.reviewCleared` в `event_log`;
- повторные запуски идемпотентны, дублей писем и состояний нет;
- задача регистрируется в планировщике (`scheduler.php list`), расписание `0 * * * *`;
- тесты откатывают за собой назначение, состояние, `email_log` и `event_log`.

## 5. Известные ограничения и что доделать после интеграции

| № | Что | Почему важно | Предложение |
|---|---|---|---|
| 1 | **Нет запуска по расписанию.** В образе установлен `cron`, но он не запускается (в `pkp-start` закомментирован, `docker/entrypoint.sh` его не стартует). Запись образа `pkp-run-scheduled` вызывает `tools/runScheduledTasks.php`, которого в OJS 3.5 нет | Без запуска задача сама не сработает ни разу | Запускать `php lib/pkp/tools/scheduler.php run` раз в минуту (cron в контейнере, cron хоста или отдельный сервис Compose). Набросок записи для `docker/entrypoint.sh`: `* * * * * www-data cd /var/www/html && /usr/local/bin/php lib/pkp/tools/scheduler.php run >> /tmp/scheduler.log 2>&1`. Не проверено, нужен полный путь к `php`, у cron урезанный `PATH` |
| 2 | **Сбой почты не останавливает цепочку.** `Mailer::sendSymfonyMessage` ловит `TransportException`, пишет `error_log` и возвращает `null`, плагин об ошибке не узнаёт | При недоступной почте рецензента снимут без письма и без повторной попытки | Проверять результат отправки и не двигать этап при неудаче. Требует правки `ReviewerChainService` |
| 3 | **Запоздавшие назначения получают письма пачкой.** Если на первом запуске с даты отсчёта прошло 14 дней или больше, уходят оба напоминания подряд, при 21 дне и больше напоминания и снятие подряд | Включение плагина на живом журнале затронет все старые назначения | Решение команды: отправлять только актуальный этап или оставить как есть. Вариант правки подготовлен, в основную ветку не вошёл |
| 4 | Уведомление редактору использует шаблон `REVIEWER_UNASSIGN`, написанный для рецензента | Текст не подходит редактору | Отдельный шаблон для редактора |
| 5 | У плагина нет интерфейса настройки | Пороги 7 / 14 / 21 задаются в `DeadlineSettings`, не в OJS | Форма настроек, если потребуется |
| 6 | Тесты привязаны к статье 1 и журналу 1 | Другие данные потребуют правки тестов | `REVIEW_ID` задаётся через окружение, статья и журнал пока фиксированы |
| 7 | Не проверено: несколько журналов, несколько статей одновременно, английская локаль, ветка «отмена вместо удаления» при снятии, реальный запуск по часам | Нет подтверждения | Проверить на сервере после интеграции |

## 6. Запуск

### Локально (Mailpit)

```bash
cd ~/vestnik
sh start.sh                     # режим Mailpit, письма не уходят наружу
docker compose ps               # db, ojs, mailpit в статусе Up
```

Mailpit: http://127.0.0.1:8025, OJS: http://localhost:8080.

Режим почты проверяется так (должно быть `mailpit`):

```bash
docker compose exec -T ojs grep -m1 "^smtp_server" /var/www/html/config.inc.php
```

### Реальная почта (Gmail)

`sh start.sh --gmail` включает реальную отправку через `smtp.gmail.com:587`. В `.env` нужны `SMTP_USER` и `SMTP_PASSWORD` (пароль приложения Google, не обычный пароль; нужна двухэтапная проверка). Письма уходят настоящим адресатам. После проверки вернуться командой `sh start.sh`.

### Включение плагина

Настройки → Сайт → Плагины → Общие плагины → Vestnik Deadlines. Проверка в БД:

```bash
docker compose exec -T db sh -c 'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE" -e "SELECT plugin_name, context_id, setting_name, setting_value FROM plugin_settings WHERE plugin_name LIKE \"%eadline%\";"'
```

Должна быть строка `enabled = 1`.

### Запуск задачи вручную

```bash
docker compose exec -T ojs php /var/www/html/lib/pkp/tools/scheduler.php list | grep -i vestnik
docker compose exec -T ojs php /var/www/html/lib/pkp/tools/scheduler.php run
```

## 7. Тесты и показ

Все тесты запускаются на Mailpit и в конце откатывают данные.

```bash
# цепочка 7 / 10 / 14 / стоп / 21 для назначения 1
docker compose exec -T ojs php /var/www/html/plugins/generic/vestnikDeadlines/tests/run_chain.php 2>&1 | grep -v Deprecated

# то же для другого назначения
docker compose exec -T -e REVIEW_ID=2 ojs php /var/www/html/plugins/generic/vestnikDeadlines/tests/run_chain.php 2>&1 | grep -v Deprecated

# сценарии показа: chain | confirmed | declined | cancelled | completed
docker compose exec -T -e REVIEW_ID=1 -e SCENARIO=confirmed ojs php /var/www/html/plugins/generic/vestnikDeadlines/tests/demo_scenario.php 2>&1 | grep -v Deprecated

# пошаговый показ (если файл есть)
bash plugins/generic/vestnikDeadlines/tests/demo.sh
```

Ожидаемый результат `run_chain.php`:

```
Day + 7 -> stage=1, stopped=null
Day +10 -> stage=1, stopped=null
Day +14 -> stage=2, stopped=null
Stop +21d -> stage=2, stopped=responded_or_cancelled, exists=yes
Withdraw +21d -> stage=3, exists=no, event=log.review.reviewCleared
Cleanup done.
```

Количество писем в Mailpit: 4 на цепочку одного рецензента (2 напоминания рецензенту, письмо о снятии рецензенту, уведомление редактору) и по 1 в сценариях остановки.

### Что в показе настоящее и что подменено

- Настоящее: код плагина, шаблоны писем OJS, отправка по SMTP в Mailpit, записи в БД, снятие назначения.
- Подменено: время (`Clock`) и ответ рецензента (правка строки в БД вместо действия в интерфейсе).
- Не показано: запуск по расписанию и действия рецензента в интерфейсе OJS.

Тесты откатываются, поэтому на сайте OJS после прогона следов нет (письма остаются только в Mailpit). Чтобы увидеть следы в интерфейсе, нужен прогон без отката и последующее восстановление БД из копии.

## 8. Проверка после вливания ветки в main

Выполнять на свежем клоне или после `git pull` на `main`.

### 8.1. Состав и конфликты

```bash
git checkout main && git pull
git log --oneline -5
find plugins/generic/vestnikDeadlines -type f | sort
```

Должны быть файлы из раздела 2. Не должно быть `ReviewDeadlineProbeTask.php` и `schema.xml`. Проверка, что в коде не осталось ссылок на пробную задачу:

```bash
grep -rn "ProbeTask" plugins/generic/vestnikDeadlines || echo "ссылок нет"
```

### 8.2. Запуск стенда

```bash
sh start.sh
docker compose ps
for f in VestnikDeadlinesPlugin.php classes/Clock.php classes/DeadlineSettings.php classes/ReviewerChainService.php classes/tasks/ReviewDeadlineChainTask.php tests/run_chain.php; do
  docker compose exec -T ojs php -l /var/www/html/plugins/generic/vestnikDeadlines/$f
done
```

Во всех файлах `No syntax errors`. В логах не должно быть `failed to be registered`:

```bash
docker compose logs --tail=100 ojs | grep -i "vestnikDeadlines\|failed to be registered\|exception"
```

### 8.3. Таблица и плагин

```bash
docker compose exec -T db sh -c 'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE" -e "SHOW CREATE TABLE vestnik_deadline_states\G"'
```

Должен быть `UNIQUE KEY vestnik_deadline_states_review_id_idx (review_id)`. Если таблицы нет (чистая установка, плагин не включался), включите плагин в интерфейсе и повторите. Если таблица так и не появилась, это дефект миграции.

### 8.4. Задача в планировщике

```bash
docker compose exec -T ojs php /var/www/html/lib/pkp/tools/scheduler.php list 2>&1 | grep -i vestnik
```

Ожидается строка с `ReviewDeadlineChainTask` и `0 * * * *`.

### 8.5. Тест цепочки на Mailpit

```bash
curl -s -X DELETE http://127.0.0.1:8025/api/v1/messages
docker compose exec -T ojs php /var/www/html/plugins/generic/vestnikDeadlines/tests/run_chain.php 2>&1 | grep -v Deprecated
curl -s http://127.0.0.1:8025/api/v1/messages | python3 -c "
import sys, json
d = json.load(sys.stdin); print('писем:', d['total'])
for m in d['messages']: print(m['To'][0]['Address'], '|', m['Subject'])"
```

Ожидается вывод из раздела 7 и 4 письма. Если на статье несколько редакторов, писем больше.

### 8.6. Состояние БД после теста

```bash
docker compose exec -T db sh -c 'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE" -e "
SELECT COUNT(*) AS states FROM vestnik_deadline_states;
SELECT COUNT(*) AS test_events FROM event_log WHERE message=\"log.review.reviewCleared\";
SELECT review_id, date_notified, date_confirmed, declined, cancelled, date_completed FROM review_assignments;"'
```

`states = 0`, `test_events = 0`, назначения в исходном виде.

### 8.7. Запуск по расписанию (после настройки cron)

```bash
docker compose exec -T ojs sh -c 'ps -eo pid,args | grep "[c]ron"'
docker compose exec -T ojs tail -20 /tmp/scheduler.log
```

Процесс `cron` должен быть запущен, в логе планировщика должны появляться строки `Running [...]`. Живая проверка на реальном времени:

1. Запомнить число записей в `email_log` и очистить Mailpit.
2. Состарить дату уведомления у тестового назначения (больше 7, меньше 14 дней).
3. Дождаться начала часа, когда должна сработать задача. Ожидается `last_sent_stage = 1` и одно письмо. Повторный запуск в следующий час письма не добавляет.
4. Вернуть дату уведомления и удалить созданное состояние и записи из `email_log`.

Проверку `+21` на живых данных не проводить: она удалит назначение.

### 8.8. Реальная почта (по необходимости)

Только по согласованию, письма уходят настоящим адресатам. Порядок описан в разделе 6.

## 9. Критерии готовности интеграции

- [ ] Ветка влита в `main`, пробной задачи и `schema.xml` в репозитории нет
- [ ] Стенд запускается командой `sh start.sh`, плагин не пишет ошибок регистрации
- [ ] Таблица состояний с уникальным индексом на месте
- [ ] `run_chain.php` проходит целиком, 4 письма, откат чистый
- [ ] Остановка по подтверждению, отказу, отмене и сданной рецензии проверена (`demo_scenario.php`)
- [ ] Cron запускает `scheduler.php run` раз в минуту
- [ ] Решено, что делать с запоздавшими назначениями (ограничение 3)
- [ ] Решено, как обрабатывать сбой почты (ограничение 2)
- [ ] Живая проверка по расписанию выполнена хотя бы один раз
- [ ] Старый пароль приложения Gmail отозван, новый лежит только на сервере
