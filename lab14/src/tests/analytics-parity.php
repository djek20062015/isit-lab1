<?php
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Models/AnalyticsCH.php';
$queries=[
 'by_type'=>"SELECT type,count(*) AS total FROM audit_events GROUP BY type ORDER BY total DESC,type",
 'by_day'=>"SELECT occurred_at::date::text AS day,count(*) AS total FROM audit_events WHERE occurred_at>=current_date-13 AND occurred_at<current_date+1 GROUP BY day ORDER BY day",
 'top_users'=>"SELECT u.name,u.role,count(*) AS actions FROM audit_events e JOIN users u ON u.id=e.user_id GROUP BY u.id,u.name,u.role ORDER BY actions DESC,u.name LIMIT 5",
 'by_category'=>"SELECT category,count(*) AS total,round(100.0*count(*)/sum(count(*)) OVER (),2) AS percent FROM audit_events WHERE occurred_at>=current_date-6 AND occurred_at<current_date+1 GROUP BY category ORDER BY total DESC,category",
 'by_hour'=>"SELECT extract(hour FROM occurred_at)::integer AS hour,count(*) AS total FROM audit_events GROUP BY hour ORDER BY total DESC,hour",
 'errors'=>"SELECT occurred_at::date::text AS day,count(*) AS total,count(*) FILTER (WHERE type='server_error') AS errors,round(100.0*count(*) FILTER (WHERE type='server_error')/count(*),2) AS percent FROM audit_events GROUP BY day ORDER BY day",
 'search'=>"SELECT details->>'query' AS query,count(*) AS total,count(*) FILTER (WHERE (details->>'found')::bigint=0) AS no_results,round(avg((details->>'took_ms')::numeric),2) AS avg_ms FROM audit_events WHERE type='search' GROUP BY query ORDER BY total DESC,query",
];
$ch=AnalyticsCH::run();$fail=0;
foreach($queries as $name=>$sql){
 $pg=db()->query($sql)->fetchAll();$right=$ch[$name];
 // Normalize numerical serialization differences between PostgreSQL and ClickHouse.
 $normal=fn($rows)=>array_map(fn($r)=>array_map(fn($v)=>is_numeric($v)?round((float)$v,2):(string)$v,$r),$rows);
 $ok=$normal($pg)===$normal($right);
 echo ($ok?'PASS ':'FAIL ').$name.PHP_EOL;$fail+=!$ok;
}
exit($fail?1:0);
