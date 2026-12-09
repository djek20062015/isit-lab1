-- @query errors
SELECT toDate(occurred_at) AS day,count() AS total,countIf(type='server_error') AS errors,
 round(100.0*errors/total,2) AS percent
FROM events GROUP BY day ORDER BY day;

-- @query by_type
SELECT type,count() AS total FROM events GROUP BY type ORDER BY total DESC,type;

-- @query by_day
SELECT toDate(occurred_at) AS day,count() AS total
FROM events WHERE occurred_at>=today()-13 AND occurred_at<today()+1
GROUP BY day ORDER BY day;

-- @query top_users
SELECT user_name AS name,user_role AS role,count() AS actions
FROM events WHERE user_id!=0 GROUP BY user_id,name,role ORDER BY actions DESC,name LIMIT 5;

-- @query by_category
SELECT category,count() AS total,round(100.0*total/sum(total) OVER (),2) AS percent
FROM events WHERE occurred_at>=today()-6 AND occurred_at<today()+1 GROUP BY category ORDER BY total DESC,category;

-- @query by_hour
SELECT toHour(occurred_at) AS hour,count() AS total FROM events GROUP BY hour ORDER BY total DESC,hour;

-- @query search
SELECT JSONExtractString(details,'query') AS query,count() AS total,
 countIf(JSONExtractUInt(details,'found')=0) AS no_results,
 round(avg(JSONExtractFloat(details,'took_ms')),2) AS avg_ms
FROM events WHERE type='search' GROUP BY query ORDER BY total DESC,query;
