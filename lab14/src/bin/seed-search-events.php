<?php
require dirname(__DIR__).'/app/bootstrap.php';
$count=filter_var($argv[1]??'2000',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
if($count===false)exit(1);
$sql=<<<'SQL'
INSERT INTO audit_events(occurred_at,type,category,user_id,description,details,ip,request_id)
SELECT now() - make_interval(days=>g%30,hours=>g%12), 'search','search',1+g%3,'Синтетический поиск',
jsonb_build_object('synthetic',true,'query',(ARRAY['технологии','Технопарк','дизайн','мастер-класс','архив 2030','музыкальные вечера'])[1+g%6],
'found',CASE WHEN g%6 IN (4,5) THEN 0 ELSE 1+g%19 END,'took_ms',10+g%120,'engine','opensearch'),
('10.0.0.'||(1+g%20))::inet,substr(md5('search:'||g||':'||clock_timestamp()),1,16)
FROM generate_series(1,CAST(:count AS integer)) g
SQL;
$stmt=db()->prepare($sql);$stmt->execute(['count'=>$count]);
echo 'Добавлено поисковых событий: '.$stmt->rowCount().PHP_EOL;
