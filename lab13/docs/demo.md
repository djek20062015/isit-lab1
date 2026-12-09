# Демонстрация

Из lab13/src после запуска контейнеров и сервера:

```powershell
php bin/search-check.php
curl.exe http://localhost:9200/eventmanager_events/_mapping?pretty
curl.exe http://localhost:9200/eventmanager_events/_count?pretty
curl.exe http://localhost:9200/eventmanager_events/_doc/1?pretty
php bin/search-demo.php "технологии"
php bin/search-demo.php "технолгий"
php bin/search-demo.php "данных базам"
php bin/search-demo.php "Технопарк"
php bin/search-demo.php "интерфейсы"
```

Проверка API в PowerShell:
```powershell
$base = 'http://127.0.0.1:8000'
$token = (Invoke-RestMethod "$base/api/auth/login" -Method Post -ContentType 'application/json' -Body '{"email":"anna@example.com","password":"123456"}').token
$auth = @{Authorization="Bearer $token"}
Invoke-RestMethod "$base/api/search?q=$([uri]::EscapeDataString('технологии'))" -Headers $auth
Invoke-RestMethod "$base/api/audit/events?type=search" -Headers $auth
```

При остановленном воркере search изменить название мероприятия через PATCH. Поиск показывает старое название, очередь содержит задачу. Выполнить `php bin/queue-stats.php --ready` и `php bin/worker.php --queue=search --until-empty`. Повторный поиск находит новое название. При остановке OpenSearch через docker compose stop opensearch API продолжает отвечать с X-Search-Engine: postgres. После docker compose start opensearch дождаться успешного search-check. Если сообщения остались в dead, запустить reindex.
