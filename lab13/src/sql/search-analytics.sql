-- Частые поисковые запросы и количество запросов без результата.
SELECT details->>'query' AS query,count(*) AS total,
 count(*) FILTER (WHERE details->>'found'='0') AS no_results
FROM audit_events WHERE type='search'
GROUP BY query ORDER BY total DESC,query LIMIT 20;
