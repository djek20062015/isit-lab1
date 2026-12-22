<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/tests/http.php';
require dirname(__DIR__).'/tests/system-helpers.php';

$base=rtrim(getenv('APP_URL')?:'http://127.0.0.1:8000','/');
foreach($argv as $argument)if(str_starts_with($argument,'--url='))$base=rtrim(substr($argument,6),'/');
$strict=in_array('--strict',$argv,true);
$fail=0;
function probe(string $name,callable $run,bool $optional=false): void
{
    global $fail,$strict;
    try {
        $message=$run();
        echo "✔ $name".($message?' · '.$message:'').PHP_EOL;
    } catch (Throwable $e) {
        $skip=$optional&&!$strict;
        $fail+=(int)!$skip;
        echo ($skip?'—':'✘')." $name · ".$e->getMessage().PHP_EOL;
    }
}
function requireCheck(bool $condition,string $message): void
{
    if(!$condition)throw new RuntimeException($message);
}
probe('PostgreSQL',function(){
    foreach(['events','venues','users','auth_tokens','cache_revisions','notifications','report_requests','job_outbox','audit_events','analytics_outbox','ai_jobs'] as $name){
        $query=db()->prepare('SELECT to_regclass(:name)');$query->execute(['name'=>$name]);
        requireCheck($query->fetchColumn()!==null,'Нет таблицы '.$name.'. Выполните bin/init-db.php.');
    }
    return db()->query('SHOW server_version')->fetchColumn();
});
probe('Redis',function(){requireCheck((bool)(new Queue('default'))->redis()->ping(),'Проверьте REDIS_HOST и REDIS_PORT.');return 'PING';});
probe('REST API и вход',function() use (&$token,&$requestId) {
    requireCheck(callApi('GET','/api/auth/me')['status']===401,'Ожидался HTTP 401 без токена');
    $login=callApi('POST','/api/auth/login',['email'=>'anna@example.com','password'=>'123456']);
    $token=$login['json']['token']??null;
    $requestId=responseHeader($login,'X-Request-Id');
    requireCheck($login['status']===200&&is_string($token),'Проверьте учётную запись в учебной базе');
    return '401 без токена, 200 после входа';
});
probe('Кеш',function() use (&$token) {
    $one=callApi('GET','/api/events/1',null,$token);
    $two=callApi('GET','/api/events/1',null,$token);
    requireCheck($two['status']===200&&$one['json']===$two['json']&&responseHeader($two,'X-Cache')==='HIT','Повторный ответ не получен из Redis');
    return 'повторный запрос HIT';
});
probe('Очередь и воркер',function() use (&$token) {
    $response=callApi('POST','/api/reports',null,$token);
    $url=responseHeader($response,'Location');
    requireCheck($response['status']===202&&$url!==null,'Не удалось заказать пробный CSV');
    // При отдельном воркере ожидаем результат. Иначе запускаем одноразовый воркер.
    $lock=fopen(dirname(__DIR__).'/storage/worker-reports.lock','c');
    if($lock&&flock($lock,LOCK_EX|LOCK_NB)){
        flock($lock,LOCK_UN);fclose($lock);
        requireCheck(runPhp('bin/worker.php',['--queue=reports','--until-empty'])===0,'Одноразовый воркер завершился с ошибкой');
    }elseif($lock)fclose($lock);
    for($i=0;$i<20;$i++){
        $result=callApi('GET',$url,null,$token);
        if(($result['json']['status']??'')==='done')return 'queued → done';
        usleep(150000);
    }
    throw new RuntimeException('Пробный отчёт остался в очереди');
});
probe('Журнал',function() use (&$token,&$requestId) {
    $r=callApi('GET','/api/audit/events?request_id='.rawurlencode($requestId??''),null,$token);
    requireCheck(($r['json'][0]['type']??'')==='login','Вход отсутствует в журнале');
    return 'request_id совпал';
});
probe('OpenSearch',function(){
    requireCheck(getenv('SEARCH_ENABLED')!=='0','Отключён настройкой SEARCH_ENABLED');
    $v=Search::ping();
    $count=Search::request('GET','/eventmanager_events/_count')['json']['count']??null;
    requireCheck(is_int($count),'Постройте индекс командой bin/reindex.php.');
    return ($v['version']['number']??'версия неизвестна').", документов $count";
},true);
probe('ClickHouse',function(){
    requireCheck(getenv('CLICKHOUSE_ENABLED')!=='0','Отключён настройкой CLICKHOUSE_ENABLED');
    $data=ClickHouse::query('SELECT count() AS total FROM events');
    return 'событий '.($data[0]['total']??0);
},true);
probe('Grafana',function(){
    $url=getenv('GRAFANA_URL')?:'http://127.0.0.1:'.(getenv('GRAFANA_PORT')?:'3000');
    $c=curl_init(rtrim($url,'/').'/api/health');
    curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>2]);
    $raw=curl_exec($c);$status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);
    requireCheck($status===200&&is_string($raw)&&((json_decode($raw,true)['database']??'')==='ok'),'Проверьте профиль analytics.');
    return 'API health';
},true);
probe('AI',function() use (&$token){
    $status=callApi('GET','/api/ai/status',null,$token);
    $r=callApi('POST','/api/events/1/ai/summary',null,$token);
    requireCheck($r['status']===200&&is_string($r['json']['text']??null),'Проверьте AI_MODE и запустите bin/ai-check.php.');
    return $status['json']['mode'];
});
echo "Ошибок: $fail\n";
exit((int)($fail>0));
