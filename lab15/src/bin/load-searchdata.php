<?php
require dirname(__DIR__).'/app/bootstrap.php';
$count=filter_var($argv[1]??'100000',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
if($count===false){fwrite(STDERR,"Количество от 1 до 1000000\n");exit(1);}
$stmt=db()->prepare(file_get_contents(dirname(__DIR__).'/sql/searchdata.sql'));$stmt->execute(['count'=>$count]);db()->exec('ANALYZE events');
echo 'Добавлено мероприятий: '.$stmt->rowCount().'; всего: '.db()->query('SELECT count(*) FROM events')->fetchColumn().PHP_EOL;
