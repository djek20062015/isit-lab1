-- @query error_rate
SELECT occurred_at::date AS day, count(*) AS total,
 count(*) FILTER (WHERE type='server_error') AS errors,
 round(100.0*count(*) FILTER (WHERE type='server_error')/count(*),2) AS percent
FROM audit_events GROUP BY day ORDER BY day;

-- @query by_type
SELECT type,count(*) AS total FROM audit_events GROUP BY type ORDER BY total DESC,type;

-- @query top_users
SELECT u.name,u.role,count(*) AS actions FROM audit_events e JOIN users u ON u.id=e.user_id
GROUP BY u.id,u.name,u.role ORDER BY actions DESC,u.id LIMIT 5;

-- @query by_day
SELECT days.day::date AS day,count(e.id) AS total
FROM generate_series(current_date-13,current_date,interval '1 day') days(day)
LEFT JOIN audit_events e ON e.occurred_at>=days.day AND e.occurred_at<days.day+interval '1 day'
GROUP BY days.day ORDER BY days.day;

-- @query by_category
SELECT category,count(*) AS total,round(100.0*count(*)/sum(count(*)) OVER (),2) AS percent
FROM audit_events GROUP BY category ORDER BY total DESC,category;

-- @query by_hour
SELECT extract(hour FROM occurred_at)::integer AS hour,count(*) AS total
FROM audit_events GROUP BY hour ORDER BY total DESC,hour;

-- @query suspicious
SELECT ip::text AS ip,date_trunc('hour',occurred_at) AS hour,count(*) AS failures
FROM audit_events WHERE type='login_failed' AND ip IS NOT NULL
GROUP BY ip,date_trunc('hour',occurred_at) HAVING count(*)>=5 ORDER BY failures DESC,hour,ip;
