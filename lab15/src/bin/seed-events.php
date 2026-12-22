<?php
require dirname(__DIR__).'/app/bootstrap.php';
$count=20000;
foreach(array_slice($argv,1) as $arg){
    if(str_starts_with($arg,'--count='))$count=filter_var(substr($arg,8),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
    elseif($arg!=='--clear')throw new InvalidArgumentException('Неизвестный аргумент');
}
if($count===false)throw new InvalidArgumentException('Неверное количество');
$pdo=db();
$pdo->beginTransaction();
try {
    if(in_array('--clear',$argv,true))$pdo->exec("DELETE FROM audit_events WHERE details->>'synthetic'='true'");
    $sql=<<<'SQL'
WITH days AS (
 SELECT current_date - d AS day FROM generate_series(0,29) d
), hours AS (
 SELECT day,h, CASE WHEN extract(isodow FROM day)<=5 THEN 4 ELSE 1 END *
               CASE WHEN h BETWEEN 9 AND 17 THEN 5 ELSE 1 END AS weight
 FROM days CROSS JOIN generate_series(0,23) h
), slots AS (
 SELECT day,h,row_number() OVER(ORDER BY day,h,n) AS slot
 FROM hours CROSS JOIN LATERAL generate_series(1,weight) n
), samples AS (
 SELECT g, s.day,s.h, mod(g*37,100) AS roll
 FROM generate_series(1,CAST(:count AS integer)) g
 JOIN slots s ON s.slot=1+mod(g*7919,(SELECT count(*) FROM slots))
), typed AS (
 SELECT *,CASE
 WHEN day=current_date-7 AND roll<35 THEN 'server_error'
 WHEN roll<3 THEN 'server_error' WHEN roll<11 THEN 'login_failed'
 WHEN roll<27 THEN 'login' WHEN roll<35 THEN 'logout'
 WHEN roll<78 THEN 'event_updated' WHEN roll<89 THEN 'event_created'
 WHEN roll<94 THEN 'event_deleted' WHEN roll<98 THEN 'venue_updated' ELSE 'report_requested' END AS type
 FROM samples
)
INSERT INTO audit_events(occurred_at,type,category,user_id,entity_type,entity_id,description,details,ip,request_id)
SELECT least((day::timestamp + make_interval(hours=>h,mins=>mod(g*17,60))) AT TIME ZONE 'UTC', now()),
 type, CASE WHEN type IN ('login','logout','login_failed') THEN 'auth' WHEN type='server_error' THEN 'system' ELSE 'data' END,
 CASE WHEN type='login_failed' AND roll%2=0 THEN NULL WHEN type='venue_updated' THEN 1
      WHEN type IN ('event_created','event_updated','event_deleted','report_requested') THEN CASE WHEN type='event_deleted' THEN 1 WHEN mod(g*13,10)<8 THEN 2 ELSE 1 END
      WHEN mod(g*13,10)<6 THEN 2 WHEN mod(g*13,10)<9 THEN 1 ELSE 3 END,
 CASE WHEN type LIKE 'event_%' THEN 'event' WHEN type='venue_updated' THEN 'venue' WHEN type='report_requested' THEN 'report' END,
 CASE WHEN type LIKE 'event_%' THEN 1+mod(g,7) WHEN type='venue_updated' THEN 1+mod(g,4) END,
 'Синтетическое событие '||type,
 jsonb_build_object('synthetic',true) ||
 CASE WHEN type='login_failed' THEN jsonb_build_object('reason','wrong_password')
      WHEN type='event_updated' THEN jsonb_build_object('changed',jsonb_build_array('status'))
      WHEN type='server_error' THEN jsonb_build_object('status',500,'incident',day=current_date-7)
      ELSE '{}'::jsonb END,
 ('10.0.0.'||(1+mod(g,20)))::inet,substr(md5('synthetic:'||g||':'||clock_timestamp()),1,16)
FROM typed
SQL;
    $stmt=$pdo->prepare($sql);$stmt->execute(['count'=>$count]);
    $pdo->commit();
    echo "Добавлено синтетических событий: ".$stmt->rowCount()."; период: 30 календарных дней UTC\n";
}catch(Throwable $error){$pdo->rollBack();throw $error;}
