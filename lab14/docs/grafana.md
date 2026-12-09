# Панель Grafana

Панель загружается автоматически из src/grafana/dashboards/events.json. Источник uid eventmanager-clickhouse, HTTP-подключение, база analytics; конфигурация в provisioning/datasources/clickhouse.yml. Период UTC, последние 30 дней, обновление 30 с.

| Панель | Тип | SQL |
|---|---|---|
| События по типам | Bar chart | GROUP BY type, count() |
| События по дням | Time series | toStartOfDay(occurred_at) AS time, count() |
| События по категориям | Pie chart | GROUP BY category |
| Самые активные участники | Table | user_name, user_role, count(), user_id != 0 |
| Доля ошибок по дням | Time series | countIf(type='server_error')/count() × 100 |
| Поиск без результата | Table | JSONExtractString(details,'query'), found=0 |
| Последние события | Table | ORDER BY occurred_at DESC,id DESC LIMIT 20 |

Все семь запросов используют макрос $__timeFilter(occurred_at). При редактировании из интерфейса сохранить экспорт JSON в репозитории; provisioning повторно прочитает файл. В лабораторной конфигурации UI-запись отключена, чтобы файл оставался источником истины.

Проверка: заполнить журнал, выполнить export-events.php --all, открыть Dashboard. Скрипт tests/grafana-tests.php отправляет содержимое каждой панели через API Grafana. Для нестандартного адреса задать GRAFANA_URL.

## Условия фактической проверки

Grafana 11.6.5 и ClickHouse 25.8.12.129 запущены в тестовой Linux-среде. В ней Unix domain sockets недоступны, поэтому для проверки backend официального плагина ClickHouse 4.11.0 собран из исходников с единственным изменением транспорта go-plugin: loopback TCP вместо Unix socket. SQL, макросы, драйвер, frontend и данные совпадают с обычной версией плагина. В Docker Compose указан штатный официальный плагин без изменений. Все семь panel API запросов вернули данные. [Протокол](evidence/grafana-tests.txt).
