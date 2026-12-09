<?php
require dirname(__DIR__).'/app/bootstrap.php';
$n=filter_var($argv[1]??'5000000',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000000]]);
if($n===false)exit(1);
ClickHouse::init();ClickHouse::request('DROP TABLE IF EXISTS events_big');
ClickHouse::request("CREATE TABLE events_big AS events ENGINE=MergeTree PARTITION BY toYYYYMM(occurred_at) ORDER BY (toDate(occurred_at),type,id)");
$sql=<<<'SQL'
INSERT INTO events_big SELECT number+1 AS id,
 toDateTime64(toDate('2026-12-01'),3,'UTC') - toIntervalSecond(number%2592000) AS occurred_at,
 ['login','logout','login_failed','event_updated','event_created','event_deleted','server_error','search'][1+number%8] AS type,
 ['auth','auth','auth','data','data','data','system','search'][1+number%8] AS category,
 toUInt32(number%4) AS user_id,
 ['','Анна Петрова','Игорь Смирнов','Мария Волкова'][1+number%4] AS user_name,
 ['','manager','editor','viewer'][1+number%4] AS user_role,
 'event', number%1000, concat('Синтетическое аналитическое событие ',toString(number%1000)),
 '{"synthetic":true}',concat('10.0.0.',toString(1+number%20)),left(hex(MD5(toString(number))),16)
FROM numbers({n:UInt64})
SQL;
$start=microtime(true);ClickHouse::request($sql,['n'=>$n],timeout:300);
printf("ClickHouse: %d строк, %.3f с\n",$n,microtime(true)-$start);
