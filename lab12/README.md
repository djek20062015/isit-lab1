# Лабораторная работа № 12. Сбор и обработка событий информационной системы

Курс: Архитектура современных информационных систем.
Предметная область: EventManager (управление мероприятиями).

## Цель

Реализовать регистрацию действий пользователей и ошибок, хранить структурированный журнал в PostgreSQL и подготовить данные для аналитической обработки.

## Запуск

Требуются PostgreSQL 16, Redis 7 (через Docker Compose), PHP 8.2+ с расширениями pdo_pgsql, redis, curl, mbstring, Git. Из каталога `lab12/src`:

```powershell
docker compose up -d --wait
php bin/reset-db.php
php bin/events-check.php
$env:APP_DEBUG = '1'
php -S 127.0.0.1:8000 -t public public/router.php
```

Адрес клиента: http://127.0.0.1:8000/client/. Учебные пользователи: anna@example.com (руководитель), igor@example.com (редактор), maria@example.com (наблюдатель), пароль 123456. Порты PostgreSQL и Redis: 5434 и 6381; база eventapp12. Для других портов используются одинаковые DB_PORT и REDIS_PORT при запуске контейнеров и PHP. Для Linux можно использовать `APP_DEBUG=1 PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8000 -t public public/router.php`.

В отдельном терминале из `lab12/src`:
```powershell
php bin/events-tail.php --type=login --limit=5
php bin/seed-events.php --clear
php bin/analytics.php
```

Перед тестами остановить воркеры, завершить активные запросы и пересоздать учебную базу отдельно для каждого набора:

```powershell
php bin/reset-db.php
php tests/api-tests.php
php bin/reset-db.php
php tests/cache-tests.php
php bin/reset-db.php
php tests/queue-tests.php
```

Для проверки очередей и экспорта доступны прежние команды `php bin/worker.php` и `php bin/worker.php --queue=reports`. Для регрессионных тестов очереди внешние воркеры должны быть остановлены. Скрипт reset-db пересоздаёт учебные таблицы и удаляет учебные CSV; его нельзя применять к рабочей базе.

## Структура и регистрация

Таблица `audit_events` отделена от существующей таблицы мероприятий `events`. Поля: id, occurred_at (TIMESTAMPTZ), type, category, user_id, entity_type, entity_id, description, details (JSONB), ip (INET), request_id. Индексы по времени, типу и времени, автору и времени, request_id.

| Группа | Регистрируемые факты |
|---|---|
| auth | login, logout, login_failed |
| data | создание, изменение, удаление мероприятия, площадки и категории; заказ и скачивание отчётов |
| system | server_error (500/503) |

Всего 15 типов. Вход передаёт ID явно, выход использует автора, определённого до отзыва токена. Изменения регистрируются после фиксации SQL. Ошибки записи перехватываются классом Events. Очистка details рекурсивна и учитывает регистр и разделители. Заголовок X-Request-Id связывает ответ с журналом. [Полная модель событий и правила](docs/events.md).

## Просмотр журнала

Руководителю доступен `GET /api/audit/events`. Остальные авторизованные роли получают 403. Маршрут `/api/events` сохранён для мероприятий из прежних работ. Все фильтры необязательны: type, category, user_id, from, to, sort (time/-time), limit (1–100), offset, request_id. Обе даты включительны в UTC. X-Total-Count показывает число подходящих строк до пагинации, данные и количество читаются в одном снимке. Неверные параметры дают 422.

```powershell
$token = (Invoke-RestMethod 'http://127.0.0.1:8000/api/auth/login' -Method Post -ContentType 'application/json' -Body '{"email":"anna@example.com","password":"123456"}').token
$headers = @{Authorization="Bearer $token"}
Invoke-WebRequest 'http://127.0.0.1:8000/api/audit/events?type=login&limit=5' -Headers $headers
Invoke-WebRequest 'http://127.0.0.1:8000/api/debug/error' -Headers $headers
php bin/events-tail.php --type=server_error
```

Учебная ошибка доступна руководителю только при APP_DEBUG=1. По номеру из заголовка X-Request-Id можно найти конкретный запрос через параметр request_id.

![Проверка записи и корреляция](images/verification.png)

## Аналитика

В [sql/analytics.sql](src/sql/analytics.sql) семь запросов: доля ошибок по дням, частота типов, топ пользователей, активность за 14 дней, доли категорий, часовые пики и подозрительные попытки входа (от пяти с IP за календарный час). Данные сгенерированы за 30 календарных дней и помечены synthetic=true. Служебный параметр --clear удаляет только эти синтетические записи перед новой генерацией.

| Тип | Количество |
| --- | --- |
| event_updated | 8600 |
| login | 3070 |
| event_created | 2200 |
| login_failed | 1538 |
| logout | 1531 |
| event_deleted | 1000 |
| server_error | 861 |
| venue_updated | 800 |
| report_requested | 400 |

| Категория | Количество | Доля, % |
| --- | --- | --- |
| data | 13000 | 65.00 |
| auth | 6139 | 30.70 |
| system | 861 | 4.31 |

![Результаты анализа 20 000 событий](images/analytics.png)

Наиболее частое событие — event_updated (8 600 записей). Игорь Смирнов — самый активный участник (12 419 действий). В будни средняя активность составляет 833.6, в выходные — 207.5 событий в день. 2026-12-02 зарегистрировано 283 ошибок (34.30%). Генератор намеренно моделирует аварийный день.

[Таблицы всех запросов и подробный анализ](docs/analytics.md)

## Проверка

77 новых проверок журнала, 67 регрессионных проверок API и кеша, 35 проверок очереди. Всего **179 пройденных проверок, 0 ошибок**. Протоколы: [журнал](docs/evidence/tests.txt), [кеш](docs/evidence/cache.txt), [очередь](docs/evidence/queue.txt), [запись и секреты](docs/evidence/check.txt), [фильтры API](docs/evidence/filter.txt), [ошибка](docs/evidence/error.txt).

## Вывод

Журнал позволяет установить автора действия, связать событие с HTTP-запросом и выявить аномалии на больших выборках. Для EventManager сохранены Redis-кеширование и фоновые операции. SQL-аналитика проверена на 20 000 записях. [Контрольные вопросы](docs/questions.md) · [Подготовка к ClickHouse](docs/events.md#следующие-работы).
