<?php
require dirname(__DIR__).'/app/bootstrap.php';
$n=filter_var($argv[1]??'5000000',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000000]]);
if($n===false)exit(1);
$pdo=db();$pdo->exec('DROP TABLE IF EXISTS events_big');
$pdo->exec("CREATE UNLOGGED TABLE events_big (id bigint,occurred_at timestamptz,type text,category text,user_id integer,user_name text,user_role text,entity_type text,entity_id bigint,description text,details jsonb,ip inet,request_id text)");
$sql=<<<'SQL'
INSERT INTO events_big SELECT g+1,
 TIMESTAMPTZ '2026-12-01 00:00:00+00' - make_interval(secs=>g%2592000),
 (ARRAY['login','logout','login_failed','event_updated','event_created','event_deleted','server_error','search'])[1+g%8],
 (ARRAY['auth','auth','auth','data','data','data','system','search'])[1+g%8],
 g%4,(ARRAY['','Анна Петрова','Игорь Смирнов','Мария Волкова'])[1+g%4],
 (ARRAY['','manager','editor','viewer'])[1+g%4],'event',g%1000,
 'Синтетическое аналитическое событие '||g%1000,'{"synthetic":true}'::jsonb,
 ('10.0.0.'||(1+g%20))::inet,upper(substr(md5(g::text),1,16))
FROM generate_series(0,CAST(:n AS integer)-1) g
SQL;
$start=microtime(true);$stmt=$pdo->prepare($sql);$stmt->execute(['n'=>$n]);$pdo->exec('CREATE INDEX events_big_time ON events_big(occurred_at)');$pdo->exec('ANALYZE events_big');
printf("PostgreSQL: %d строк, %.3f с (с индексом)\n",$n,microtime(true)-$start);
