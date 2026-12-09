<?php
require dirname(__DIR__).'/app/bootstrap.php';
try{
 if(in_array('--reset',$argv,true))EventsExportJob::reset();
 if(in_array('--all',$argv,true)||in_array('--reset',$argv,true)){
  $start=microtime(true);$count=EventsExportJob::exportAll();printf("Перенесено: %d / %.3f с\n",$count,microtime(true)-$start);
 }
 $pg=(int)db()->query('SELECT count(*) FROM audit_events')->fetchColumn();
 $ch=ClickHouse::query('SELECT count() AS total,max(id) AS last_id FROM events')[0];
 printf("PostgreSQL: %d, ClickHouse: %d, max(id): %d, ожидают: %d\n",$pg,$ch['total'],$ch['last_id'],EventsExportJob::pending());
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
