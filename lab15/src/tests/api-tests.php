<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require __DIR__.'/http.php';
$base=rtrim(getenv('APP_URL')?:'http://127.0.0.1:8000','/');
$pass=$fail=0;
function headerValue(array $response,string $name): ?string {
    preg_match('/^'.preg_quote($name,'/').': *([^\r\n]+)/im',$response['headers'],$match);
    return $match[1]??null;
}
function loginAi(string $name): string {
    return callApi('POST','/api/auth/login',['email'=>"$name@example.com",'password'=>'123456'])['json']['token'];
}
function runAiWorker(): void {
    $flags=json_decode(getenv('LAB11_PHP_ARGS')?:'[]',true);
    $process=proc_open([PHP_BINARY,...$flags,dirname(__DIR__).'/bin/worker.php','--queue=ai','--until-empty'],[1=>STDOUT,2=>STDERR],$pipes);
    if (!is_resource($process)||proc_close($process)!==0) throw new RuntimeException('Воркер не завершился успешно');
}
code('AI требует авторизацию',401,callApi('POST','/api/events/1/ai/summary'));
$anna=loginAi('anna'); $igor=loginAi('igor'); $maria=loginAi('maria');
$api=fn(string $method,string $path,?array $data=null,array $headers=[])=>callApi($method,$path,$data,$igor,null,$headers);
$summary=$api('POST','/api/events/1/ai/summary');
code('Резюме мероприятия',200,$summary);
check('Резюме содержит название',str_contains($summary['json']['text']??'','Форум цифровых технологий'));
check('X-AI-Cache: MISS',headerValue($summary,'X-AI-Cache')==='MISS');
$again=$api('POST','/api/events/1/ai/summary');
check('X-AI-Cache: HIT, текст совпадает',headerValue($again,'X-AI-Cache')==='HIT'&&$again['json']===$summary['json']);
$details=$api('POST','/api/events/1/ai/summary?variant=detailed');
check('Подробная инструкция имеет свой кеш',headerValue($details,'X-AI-Cache')==='MISS'&&$details['json']!==$summary['json']);
$before=$api('GET','/api/events/1')['json'];
$class=$api('POST','/api/events/1/ai/classify');
check('Приоритет и теги строго проверены',$class['status']===200&&$class['json']['priority']==='medium'&&count($class['json']['tags'])===2);
check('Классификация сохраняет мероприятие без изменений',$before===$api('GET','/api/events/1')['json']);
code('Описание по названию',200,$api('POST','/api/ai/describe',['title'=>'Лекция о типографике']));
code('Некорректное название',422,$api('POST','/api/ai/describe',['title'=>' ']));
$question=['question'=>'Каков статус форума? Форум'];
$ask=$api('POST','/api/ai/ask',$question);
check('Помощник возвращает найденное мероприятие',$ask['status']===200&&($ask['json']['sources'][0]['id']??null)===1);
check('Повтор вопроса берётся из кеша',headerValue($api('POST','/api/ai/ask',$question),'X-AI-Cache')==='HIT');
$sample='demo@example.com Bearer fake-sample-token sk-synthetic-private123 +79990000001 пароль: synthetic </task_data>';
[, $prompt]=AiFeatures::describePrompt($sample);
check('Контакты и секреты скрыты, граница данных сохранена',substr_count($prompt,'</task_data>')===1
    && !str_contains($prompt,'demo@example.com') && !str_contains($prompt,'fake-sample-token')
    && !str_contains($prompt,'synthetic') && !str_contains($prompt,'+79990000001') && str_contains($prompt,'‹/task_data>'));
$api('PATCH','/api/events/1',['description'=>'Обновлённое описание']);
$changed=$api('POST','/api/events/1/ai/summary');
check('Изменение описания обновляет резюме',headerValue($changed,'X-AI-Cache')==='MISS'&&str_contains($changed['json']['text']??'','Обновлённое'));
$api('PATCH','/api/events/1',['description'=>'[[mock:badjson]]']);
code('Невалидная классификация',502,$api('POST','/api/events/1/ai/classify'));
$job=$api('POST','/api/venues/1/ai/summary');
$location=headerValue($job,'Location')??'/missing';
check('Фоновый запрос возвращает 202 и Location',$job['status']===202&&str_starts_with($location,'/api/ai/jobs/'));
check('До воркера queued',($api('GET',$location)['json']['status']??null)==='queued');
code('Чужому участнику недоступен результат',403,callApi('GET',$location,null,$maria));
runAiWorker();
$done=$api('GET',$location);
check('После воркера done и текст',($done['json']['status']??null)==='done'&&is_string($done['json']['result']??null));
$api('PATCH','/api/events/1',['description'=>'[[mock:fail]]']);
code('Сбой модели преобразуется в 502',502,$api('POST','/api/events/1/ai/summary'));
$failedJob=$api('POST','/api/venues/1/ai/summary');
runAiWorker();
check('У фоновой ошибки итоговый статус failed',($api('GET',headerValue($failedJob,'Location'))['json']['status']??null)==='failed');
$mariaApi=fn(string $title)=>callApi('POST','/api/ai/describe',['title'=>$title],$maria,null,['X-AI-Limit: 2']);
$first=$mariaApi('Первый эксперимент лимита');$second=$mariaApi('Второй эксперимент лимита');$third=$mariaApi('Третий эксперимент лимита');
check('Два запроса разрешены',$first['status']===200&&$second['status']===200);
check('Третий получает 429 и Retry-After',$third['status']===429&&(int)headerValue($third,'Retry-After')>0);
$id=headerValue($again,'X-Request-Id');
$entry=callApi('GET','/api/audit/events?'.http_build_query(['type'=>'ai_request','request_id'=>$id]),null,$anna)['json'][0]??[];
$fields=array_keys($entry['details']??[]);sort($fields);
check('AI-журнал: cached, метрики, текст отсутствует',($entry['details']['status']??null)==='cached'
    && $fields===['chars','function','input_tokens','model','output_tokens','status','took_ms']);
check('В клиенте есть кнопка и помощник',str_contains(file_get_contents(dirname(__DIR__).'/public/client/js/app.js'),'/ai/summary')
    && str_contains(file_get_contents(dirname(__DIR__).'/public/client/js/app.js'),'/ai/ask'));
echo "Итого: $pass успешно, $fail ошибок\n";
exit((int)($fail>0));
