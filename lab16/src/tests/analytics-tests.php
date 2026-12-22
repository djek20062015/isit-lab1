<?php
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Models/AnalyticsCH.php';
require __DIR__.'/http.php';
$base='http://127.0.0.1:8000';foreach($argv as $arg)if(str_starts_with($arg,'http'))$base=rtrim($arg,'/');
$pass=$fail=0;
function runWorker():void{
 $flags=json_decode(getenv('LAB11_PHP_ARGS')?:'[]',true);
 $p=proc_open([PHP_BINARY,...$flags,dirname(__DIR__).'/bin/worker.php','--queue=analytics','--until-empty'],[1=>STDOUT,2=>STDERR],$pipes);
 if(!is_resource($p)||proc_close($p)!==0)throw new RuntimeException('Ошибка воркера');
}
function counts(): array{
 return [(int)db()->query('SELECT count(*) FROM audit_events')->fetchColumn(),(int)ClickHouse::query('SELECT count() AS n FROM events')[0]['n']];
}
try{
 if(in_array('--skip-analytics',$argv,true)){echo "Аналитические проверки пропущены\n";exit(0);}
 ClickHouse::init();
 check('ClickHouse 25.8',str_starts_with(ClickHouse::query('SELECT version() AS v')[0]['v'],'25.8'));
 check('Параметризованный запрос',(int)ClickHouse::query('SELECT {id:UInt32}+1 AS n',['id'=>41])[0]['n']===42);
 $table=ClickHouse::query("SELECT engine,partition_key,sorting_key FROM system.tables WHERE database='analytics' AND name='events'")[0];
 check('MergeTree',$table['engine']==='MergeTree');check('Раздел по месяцу',str_contains($table['partition_key'],'toYYYYMM'));
 check('Ключ день, тип, ID',str_contains($table['sorting_key'],'toDate')&&str_contains($table['sorting_key'],'type')&&str_contains($table['sorting_key'],'id'));
 try{ClickHouse::query('SELECT * FROM nonexistent_table');check('Ошибка SQL обнаружена',false);}catch(RuntimeException $e){check('Ошибка SQL обнаружена',$e->getCode()!==503);}
 check('Пустая таблица',counts()===[0,0]);
 $login=callApi('POST','/api/auth/login',['email'=>'anna@example.com','password'=>'123456']);code('Успешный вход',200,$login);$token=$login['json']['token'];
 $bad=callApi('POST','/api/auth/login',['email'=>'unknown@example.com','password'=>'test-secret']);code('Неудачный вход',401,$bad);
 $patch=callApi('PATCH','/api/events/1',['status'=>'active'],$token);code('Изменение мероприятия',200,$patch);
 $queue=new Queue('analytics');
 check('Одна ожидающая задача при трёх событиях',$queue->stats()['ready']===1&&EventsExportJob::pending()===3);
 check('До воркера ClickHouse пуст',counts()===[3,0]);
 runWorker();check('После воркера числа совпали',counts()===[3,3]);check('Outbox подтверждён',EventsExportJob::pending()===0);
 check('Повтор не дублирует',EventsExportJob::exportAll()===0&&counts()===[3,3]);
 $unknown=ClickHouse::query("SELECT user_id,user_name,user_role,details FROM events WHERE type='login_failed'")[0];
 check('Неизвестный автор 0',$unknown['user_id']===0&&$unknown['user_name']===''&&$unknown['user_role']==='');
 check('Пароль не попадает в копию',!str_contains($unknown['details'],'test-secret'));
 check('Имя и роль перенесены',ClickHouse::query("SELECT user_name,user_role FROM events WHERE type='login'")[0]===['user_name'=>'Анна Петрова','user_role'=>'manager']);
 // Simulated ambiguous HTTP success: the row already exists, but delivery acknowledgement was lost.
 db()->exec('INSERT INTO analytics_outbox SELECT id FROM audit_events ON CONFLICT DO NOTHING');
 check('Повтор после потери ACK',EventsExportJob::exportAll()===3&&counts()===[3,3]);
 // An event with older ID is queued independently of max(id).
 db()->exec("INSERT INTO audit_events(id,occurred_at,type,category,description,details,request_id) VALUES (0,now(),'server_error','system','Запоздавшая запись','{}','lateevent0000001')");
 check('Низкий ID не пропущен',EventsExportJob::exportAll()===1&&counts()===[4,4]);
 EventsExportJob::reset();check('Сброс копии не удаляет оригинал',counts()===[4,0]);
 check('Восстановление полной копии',EventsExportJob::exportAll()===4&&counts()===[4,4]);
 $analytics=AnalyticsCH::run();
 check('Семь SQL запросов',count($analytics)===7);
 check('Сумма по типам',(int)array_sum(array_column($analytics['by_type'],'total'))===4);
 check('Сумма по дням',(int)array_sum(array_column($analytics['by_day'],'total'))===4);
 check('Сумма по часам',(int)array_sum(array_column($analytics['by_hour'],'total'))===4);
 check('Сумма категорий',(int)array_sum(array_column($analytics['by_category'],'total'))===4);
 check('Доли 100%',abs(array_sum(array_column($analytics['by_category'],'percent'))-100)<0.05);
 check('Топ пользователей',$analytics['top_users'][0]['name']==='Анна Петрова'&&(int)$analytics['top_users'][0]['actions']===2);
 $dash=json_decode(file_get_contents(dirname(__DIR__).'/grafana/dashboards/events.json'),true,512,JSON_THROW_ON_ERROR);
 check('Четыре типа панелей',!array_diff(['barchart','timeseries','piechart','table'],array_column($dash['panels'],'type')));
 check('Семь панелей',count($dash['panels'])===7);
 foreach($dash['panels'] as $panel)check('Макрос '.$panel['title'],str_contains($panel['targets'][0]['rawSql'],'$__timeFilter(occurred_at)'));
 // Optional search regression is invoked separately on a reset DB with OpenSearch.
 printf("\nИтого: %d PASS, %d FAIL\n",$pass,$fail);exit($fail?1:0);
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(2);}
