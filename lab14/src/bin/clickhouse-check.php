<?php
require dirname(__DIR__).'/app/bootstrap.php';
try{
 ClickHouse::init();
 $version=ClickHouse::query('SELECT version() AS version')[0]['version'];
 echo "ClickHouse отвечает: $version\n";
 $result=ClickHouse::query('SELECT 1 + 1 AS result')[0]['result'];
 if((int)$result!==2)throw new RuntimeException('Ошибка SELECT');
 echo "SELECT 1 + 1 = $result\n";
 $table=ClickHouse::query("SELECT engine,partition_key,sorting_key FROM system.tables WHERE database='analytics' AND name='events'")[0];
 echo json_encode($table,JSON_UNESCAPED_UNICODE).PHP_EOL;
 ClickHouse::request('CREATE TABLE IF NOT EXISTS events_check (id UInt64) ENGINE=MergeTree ORDER BY id');
 try{
  ClickHouse::request('TRUNCATE TABLE events_check');
  ClickHouse::insert([['id'=>1],['id'=>2]],'events_check');
  $count=(int)ClickHouse::query('SELECT count() AS total FROM events_check')[0]['total'];
  if($count!==2)throw new RuntimeException('Неверное количество строк');
  echo "Тестовая вставка: 2 строки, прочитано $count\n";
 }finally{ClickHouse::request('DROP TABLE IF EXISTS events_check');}
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
