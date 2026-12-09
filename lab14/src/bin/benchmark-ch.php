<?php
require dirname(__DIR__).'/app/bootstrap.php';
$queries=[
 'Типы'=>['SELECT type,count(*) AS total FROM events_big GROUP BY type ORDER BY type','SELECT type,count() AS total FROM events_big GROUP BY type ORDER BY type'],
 'Дни'=>["SELECT occurred_at::date::text AS day,count(*) AS total FROM events_big GROUP BY day ORDER BY day","SELECT toString(toDate(occurred_at)) AS day,count() AS total FROM events_big GROUP BY day ORDER BY day"],
 'Участники'=>['SELECT user_id,count(*) AS total FROM events_big WHERE user_id<>0 GROUP BY user_id ORDER BY user_id','SELECT user_id,count() AS total FROM events_big WHERE user_id!=0 GROUP BY user_id ORDER BY user_id'],
 'Категории'=>['SELECT category,count(*) AS total FROM events_big GROUP BY category ORDER BY category','SELECT category,count() AS total FROM events_big GROUP BY category ORDER BY category'],
 'Часы'=>['SELECT extract(hour FROM occurred_at)::integer AS hour,count(*) AS total FROM events_big GROUP BY hour ORDER BY hour','SELECT toHour(occurred_at) AS hour,count() AS total FROM events_big GROUP BY hour ORDER BY hour'],
 'Ошибки за неделю'=>["SELECT count(*) AS total FROM events_big WHERE type='server_error' AND occurred_at>=TIMESTAMPTZ '2026-11-24 00:00:00+00'","SELECT count() AS total FROM events_big WHERE type='server_error' AND occurred_at>=toDateTime('2026-11-24 00:00:00','UTC')"],
];
try{
 $pg=(int)db()->query('SELECT count(*) FROM events_big')->fetchColumn();$ch=(int)ClickHouse::query('SELECT count() AS n FROM events_big')[0]['n'];
 if(!$pg||$pg!==$ch)throw new RuntimeException('Нет одинаковых наборов для сравнения');
 $result=['rows'=>$pg,'queries'=>[]];
 foreach($queries as $name=>[$ps,$cs]){
  $modes=['postgres'=>fn()=>db()->query($ps)->fetchAll(),'clickhouse'=>fn()=>ClickHouse::query($cs)];
  $row=['name'=>$name];$verified=[];
  foreach($modes as $mode=>$run){
   $verified[]=array_map(fn($x)=>array_map('strval',$x),$run());$times=[];
   for($i=0;$i<3;$i++){$start=hrtime(true);$run();$times[]=(hrtime(true)-$start)/1e6;}
   $row[$mode]=array_sum($times)/count($times);$row[$mode.'_samples']=$times;
  }
  if($verified[0]!==$verified[1])throw new RuntimeException("Результаты различаются: $name");
  $result['queries'][]=$row+['verified'=>true];
 }
 $result['postgres_bytes']=(int)db()->query("SELECT pg_total_relation_size('events_big')")->fetchColumn();
 $result['clickhouse_bytes']=(int)ClickHouse::query("SELECT sum(bytes_on_disk) AS bytes FROM system.parts WHERE database='analytics' AND table='events_big' AND active")[0]['bytes'];
 echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
