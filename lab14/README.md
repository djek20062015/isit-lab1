# Лабораторная работа №14. Анализ пользовательских данных

Курс: Архитектура современных информационных систем.

**Предметная область:** EventManager — управление мероприятиями. Развитие лабораторной работы №13.

## Цель

Перенести журнал пользовательских событий в аналитическое хранилище ClickHouse, реализовать запросы агрегации и визуализировать результаты в Grafana. Сравнить обработку больших объёмов с PostgreSQL.

## Запуск из чистого клона

Требуются Git, Docker Compose, PHP 8.2+ с pdo_pgsql, redis, curl, mbstring. Из каталога `lab14/src` в Windows PowerShell:

```powershell
docker compose up -d --wait db redis clickhouse grafana
php bin/reset-db.php
php bin/clickhouse-init.php
php bin/clickhouse-check.php
$env:APP_DEBUG = '1'
php -S 127.0.0.1:8000 -t public public/router.php
```

В отдельном терминале:

```powershell
php bin/worker.php --queue=analytics
```

Клиент — http://127.0.0.1:8000/client/; вход anna@example.com / 123456. Grafana — http://127.0.0.1:3000; учебный вход admin / admin. На первой загрузке плагин ClickHouse скачивается через Интернет. Панель «Журнал событий: обзор» находится в папке EventManager. Порты PostgreSQL 5436, Redis 6383, ClickHouse 8123, Grafana 3000; при переопределении DB_PORT, REDIS_PORT, CLICKHOUSE_PORT и GRAFANA_PORT передать те же параметры процессам PHP.

OpenSearch не требуется для аналитики. При необходимости `docker compose up -d --wait opensearch`, `php bin/reindex.php` и `php bin/worker.php --queue=search`. Воркеры уведомлений и CSV запускаются командами `php bin/worker.php` и `php bin/worker.php --queue=reports`. Для reset-db остановить воркеры и активные запросы. Сброс предназначен для учебной БД. Если ClickHouse был выключен при сбросе, выполнить `php bin/export-events.php --reset` после его восстановления до возобновления выгрузки.

### Наполнение и проверки

```powershell
php bin/seed-events.php
php bin/seed-search-events.php
php bin/export-events.php --all
php bin/export-events.php --status
php bin/analytics-ch.php
php tests/analytics-parity.php
php tests/grafana-tests.php
```

В Grafana выбрать последние 30 дней. При остановленном внешнем воркере перед каждым интеграционным набором восстановить исходную базу:

```powershell
php bin/reset-db.php
php tests/api-tests.php --skip-search
php bin/reset-db.php
php tests/cache-tests.php
php bin/reset-db.php
php tests/queue-tests.php
php bin/reset-db.php
php tests/audit-tests.php
```

Проверки поиска сохранены в tests/search-tests.php и требуют отдельного запуска OpenSearch и сброса. Ключ --skip-search относится к базовому аналитическому набору. После сброса перед проверками Grafana вновь наполнить журнал, выгрузить события.

## Структура аналитического хранилища

База analytics, таблица events. PostgreSQL audit_events остаётся первичным журналом.

| Поле | Тип ClickHouse | Назначение |
|---|---|---|
| id | UInt64 | Идентификатор события |
| occurred_at | DateTime64(3, 'UTC') | Время с точностью до миллисекунды |
| type, category, user_role, entity_type | LowCardinality(String) | Повторяемые значения, словарное кодирование |
| user_id | UInt32 | 0 для неизвестного автора |
| user_name | String | Имя в момент переноса |
| entity_id | UInt64 | 0 для отсутствующего объекта |
| description, details | String | Текст и JSON дополнительных данных |
| ip, request_id | String | Диагностика и корреляция |

MergeTree хранит данные по столбцам в частях и объединяет их в фоне. PARTITION BY toYYYYMM(occurred_at) позволяет ограничивать месяцы. ORDER BY (toDate(occurred_at), type, id) группирует строки по дню и типу, помогает сжатие и пропуск гранул. Идентификатор завершает сортировку. Первичный ключ MergeTree не обеспечивает уникальности. Дубликаты предотвращаются механизмом доставки.

## Выгрузка

1. Events::log сохраняет событие в PostgreSQL. Триггер одновременно добавляет ID в analytics_outbox.
2. Events::scheduleExport использует Redis SET NX EX 60 для объединения уведомлений о работе. Воркера analytics можно запускать независимо от прочих очередей.
3. Воркер снимает ключ только при совпадении токена и читает ожидающие строки JOIN users пачками до 5000. Сеансовая advisory-блокировка PostgreSQL сериализует выгрузку, включая ручной запуск.
4. Перед вставкой проверяются ID пачки в ClickHouse, затем передаются только отсутствующие записи через JSONEachRow. После подтверждения удаляются ID outbox.
5. При сетевом отказе задача завершается с сообщением о переносе на будущее. Записи остаются в PostgreSQL, воркер периодически проверяет outbox. max(id) виден в статусе для диагностики, но не определяет доставку запоздавших событий.

Такое решение устраняет пропуски при порядке фиксации транзакций, отличном от порядка sequence. [Подробности архитектуры](docs/export.md).

## Аналитика

SQL хранится в [sql/clickhouse-analytics.sql](sql/clickhouse-analytics.sql), схема в [sql/clickhouse-schema.sql](sql/clickhouse-schema.sql). Семь запросов включают долю ошибок, частоту типов, дни, топ участников, категории за семь дней, часы и поисковые запросы. Даты и часы UTC.

## Grafana

Файл панели src/grafana/dashboards/events.json автоматически подключается через provisioning. Источник ClickHouse использует HTTP, внутри Docker обращается к clickhouse:8123. Семь визуализаций: столбцы по типам, динамика по дням, круговая по категориям, рейтинг участников, доля ошибок, поиск без результата, последние события. Каждая панель использует $__timeFilter(occurred_at). [Документация панели](docs/grafana.md).

## Аналитические результаты

После генерации и выгрузки получено 22 000 записей. Повторный перенос — 0. Запросы дают семь таблиц. Распределение за последнюю неделю:

| Категория | Число | Доля, % |
| --- | --- | --- |
| data | 2994 | 59.13 |
| auth | 1461 | 28.86 |
| search | 468 | 9.24 |
| system | 140 | 2.77 |

Лидирует event_updated (8 600 записей). В синтетическом инциденте 2026-12-02 доля ошибок составила 31.73%. [Полный анализ, таблицы и рекомендации](docs/analysis.md).

## Сравнение скорости на 5 млн событий

| Запрос | PostgreSQL, мс | ClickHouse, мс | Ускорение |
|---|---:|---:|---:|
| Типы | 497,80 | 22,39 | 22,23× |
| Дни | 1278,00 | 28,03 | 45,60× |
| Участники | 459,73 | 8,62 | 53,32× |
| Категории | 405,78 | 10,47 | 38,75× |
| Часы | 1848,63 | 35,81 | 51,62× |
| Ошибки за неделю | 227,46 | 9,16 | 24,82× |

![Диаграмма измерений](images/benchmark.png)

ClickHouse занимает 128,4 МиБ, PostgreSQL 1182,3 МиБ. [Методика, исходные результаты и выводы](docs/benchmark.md).

## Проверка

38 новых проверок аналитики и экспорта, 179 регрессионных проверок API, очереди и аудита, 7 сверок SQL и 7 живых запросов Grafana. Всего **231 успешная проверка, 0 ошибок**. Поиск не запускался по условию лабораторной. [Автотесты](docs/evidence/tests.txt) · [Проверка связи](docs/evidence/check.txt) · [Выгрузка](docs/evidence/export.txt) · [Отключение CH](docs/evidence/outage.txt) · [Восстановление](docs/evidence/restored.txt).

![Вывод проверок](images/verification.png)

## Вывод

ClickHouse обеспечил аналитические агрегации на 5 млн строк с меньшими задержками и объёмом хранения. Транзакционный outbox и фоновый воркер сохраняют работоспособность пользовательских операций при отказе аналитического хранилища. Grafana использует SQL к аналитической копии и поддерживает динамический выбор периода. [Ответы на контрольные вопросы](docs/questions.md).

Все семь запросов журнала дополнительно сверены с PostgreSQL. [Протокол](docs/evidence/parity.txt).

## Проверка Grafana

Все семь визуализаций вернули непустые ответы через API Grafana. Панель открыта в Chromium, сделан снимок всего видимого Dashboard. Для тестовой среды с ограничением локального IPC использована сборка backend плагина с loopback TCP. В Compose сохранена обычная версия официального плагина. [Протокол](docs/evidence/grafana-tests.txt) · [Условия проверки](docs/grafana.md#условия-фактической-проверки).

![Панель Grafana](images/grafana.png)
