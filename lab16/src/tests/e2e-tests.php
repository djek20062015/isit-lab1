<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require __DIR__.'/http.php';
require __DIR__.'/system-helpers.php';
$base=rtrim(getenv('APP_URL')?:'http://127.0.0.1:8000','/');
$original=$base;
$pass=$fail=0;
$skipSearch=in_array('--skip-search',$argv,true);
$skipAnalytics=in_array('--skip-analytics',$argv,true);
function loginE2e(string $name): array {
    return callApi('POST','/api/auth/login',['email'=>"$name@example.com",'password'=>'123456']);
}
function e2eWorker(string $queue): void {
    if(runPhp('bin/worker.php',["--queue=$queue",'--until-empty'])!==0)throw new RuntimeException("Воркер $queue завершился с ошибкой");
}
function auditEntry(string $token,string $id): array {
    return callApi('GET','/api/audit/events?request_id='.rawurlencode($id),null,$token)['json'][0]??[];
}
try {
    code('Неавторизованный доступ ограничен',401,callApi('GET','/api/events'));
    $anna=loginE2e('anna')['json']['token'];$igor=loginE2e('igor')['json']['token'];
    $created=callApi('POST','/api/events',['title'=>'Сквозной семинар EventManager','venue_id'=>1,'category_id'=>1,
        'starts_at'=>'2027-07-01T10:00:00+03:00','ends_at'=>'2027-07-01T12:00:00+03:00','status'=>'planned','ticket_price'=>0],$igor);
    code('Игорь создал мероприятие',201,$created);
    $id=$created['json']['id'];
    $updated=callApi('PATCH',"/api/events/$id",['status'=>'active'],$igor);
    $requestId=responseHeader($updated,'X-Request-Id');
    $jobId=responseHeader($updated,'X-Job-Id');
    check('Смена статуса немедленна и вернула ID задачи',$updated['status']===200&&$updated['json']['status']==='active'&&$jobId!==null);
    check('Уведомление ждёт воркера',callApi('GET','/api/notifications',null,$anna)['json']===[]);
    e2eWorker('default');
    $notes=callApi('GET','/api/notifications',null,$anna)['json'];
    check('Руководитель получил уведомление',($notes[0]['job_id']??null)===$jobId);
    $entry=auditEntry($anna,$requestId);
    check('Аудит связывает запрос и мероприятие',($entry['type']??null)==='event_updated'&&$entry['entity_id']===$id&&$entry['request_id']===$requestId);
    check('В аудите виден автор и переход',($entry['user_id']??null)===2&&($entry['details']['status']??null)===['planned','active']);
    if(!$skipSearch)e2eWorker('search');
    $query='/api/search?q='.rawurlencode('Сквозной семинар');
    $found=callApi('GET',$query,null,$igor);
    check('Поиск нашёл созданное мероприятие',in_array($id,array_column($found['json']['results']??[],'id'),true)
        &&($found['json']['engine']??'')===($skipSearch?'postgres':'opensearch'));
    if(!$skipAnalytics){
        e2eWorker('analytics');
        $rows=ClickHouse::query('SELECT count() AS total FROM events WHERE request_id={id:String} AND type=\'event_updated\'',['id'=>$requestId]);
        check('ClickHouse получил событие',($rows[0]['total']??0)==1);
    }
    check('AI строит резюме нового мероприятия',str_contains(callApi('POST',"/api/events/$id/ai/summary",null,$igor)['json']['text']??'','Сквозной семинар'));
    $report=callApi('POST','/api/reports',null,$igor);
    code('CSV поставлен в очередь',202,$report);
    $reportUrl=responseHeader($report,'Location');
    e2eWorker('reports');
    check('Готовый CSV содержит мероприятие',str_contains(callApi('GET',$reportUrl.'/download',null,$igor)['body'],'Сквозной семинар'));
    $first=callApi('GET','/api/venues/1/events?limit=1',null,$anna);
    $second=callApi('GET','/api/venues/1/events?limit=1&offset=1',null,$anna);
    check('Страницы площадки различаются и имеют одинаковый total',count($first['json'])===1&&count($second['json'])===1
        &&$first['json'][0]['id']!==$second['json'][0]['id']&&responseHeader($first,'X-Total-Count')===responseHeader($second,'X-Total-Count'));
    check('Кто я выполняет один SQL-запрос',responseHeader(callApi('GET','/api/auth/me',null,$igor),'X-DB-Queries')==='1');
    check('Повторная инициализация сохраняет мероприятие',runPhp('bin/init-db.php')===0&&callApi('GET',"/api/events/$id",null,$anna)['status']===200);
    $server=startServer(['REDIS_PORT'=>'1','CLICKHOUSE_ENABLED'=>'0','SEARCH_ENABLED'=>'1','OPENSEARCH_URL'=>'http://127.0.0.1:1']);
    try{
        $base=$server[1];
        $login=loginE2e('igor');code('Без Redis вход работает',200,$login);
        $offline=$login['json']['token'];
        check('Без Redis кеш BYPASS',responseHeader(callApi('GET','/api/events/1',null,$offline),'X-Cache')==='BYPASS');
        $updated=callApi('PATCH',"/api/events/$id",['status'=>'completed'],$offline);
        check('Без Redis статус меняется без X-Job-Id',$updated['status']===200&&responseHeader($updated,'X-Job-Id')===null);
        check('Отложенная задача записана в PostgreSQL',(int)db()->query("SELECT count(*) FROM job_outbox WHERE queue='default'")->fetchColumn()>0);
        code('Без Redis заказ CSV возвращает 503',503,callApi('POST','/api/reports',null,$offline));
        check('При отказе OpenSearch работает PostgreSQL',responseHeader(callApi('GET',$query,null,$offline),'X-Search-Engine')==='postgres');
    }finally{$base=$original;stopServer($server);}
    e2eWorker('default');
    $notes=callApi('GET','/api/notifications',null,$anna)['json'];
    check('После восстановления Redis воркер доставил отложенное уведомление',count($notes)===2&&str_contains($notes[0]['message'],'completed'));
    $pending=EventsExportJob::pending();
    $noClickHouse=runPhp('bin/worker.php',['--queue=analytics','--until-empty'],
        ['CLICKHOUSE_ENABLED'=>'1','CLICKHOUSE_URL'=>'http://127.0.0.1:1']);
    check('Сбой ClickHouse сохраняет журнал и отложенные записи',$pending>0&&$noClickHouse===0&&EventsExportJob::pending()===$pending);
    $server=startServer(['DB_PORT'=>'1','CLICKHOUSE_ENABLED'=>'0']);
    try{$base=$server[1];code('Без PostgreSQL сервер возвращает 503',503,loginE2e('anna'));}
    finally{$base=$original;stopServer($server);}
} catch(Throwable $e){check($e->getMessage(),false);}
echo "Сквозные проверки: $pass успешно, $fail ошибок\n";
exit((int)($fail>0));
