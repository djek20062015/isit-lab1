<?php
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Models/Analytics.php';
require __DIR__.'/http.php';
$base=rtrim($argv[1]??'http://127.0.0.1:8000','/');
$pass=$fail=0;
function hdr(array $response,string $name): ?string {
 preg_match('/^'.preg_quote($name,'/').':\s*([^\r\n]+)\r?$/im',$response['headers'],$m);return $m[1]??null;
}
function login12(string $name,string $password='123456'): array {
 return callApi('POST','/api/auth/login',['email'=>$name.'@example.com','password'=>$password]);
}
function audit(string $token,array $query=[]): array {
 return callApi('GET','/api/audit/events?'.http_build_query($query),null,$token);
}
function matching(string $token,array $response,string $type): ?array {
 $request=hdr($response,'X-Request-Id');
 $rows=audit($token,['request_id'=>$request??'','type'=>$type])['json'];
 check("Корреляция $type",is_array($rows)&&count($rows)===1&&$rows[0]['request_id']===$request);
 return $rows[0]??null;
}
try{
 $m=login12('anna');$manager=$m['json']['token'];$e=login12('igor');$editor=$e['json']['token'];$v=login12('maria');$viewer=$v['json']['token'];
 code('Вход руководителя',200,$m);
 check('Уникальные номера запросов',hdr($m,'X-Request-Id')!==hdr($e,'X-Request-Id'));
 $entry=matching($manager,$m,'login');
 check('Имя и роль автора',($entry['user_name']??null)==='Анна Петрова'&&($entry['details']['role']??null)==='manager');
 $bad=login12('igor','test-secret');code('Неверный пароль',401,$bad);
 $entry=matching($manager,$bad,'login_failed');
 check('Причина и известный автор',$entry['details']['reason']==='wrong_password'&&$entry['user_id']===2);
 check('Пароль не записан',!str_contains(json_encode($entry),'test-secret'));
 $unknown=login12('unknown','test-secret');code('Неизвестный email',401,$unknown);
 $entry=matching($manager,$unknown,'login_failed');check('Неизвестный автор NULL',$entry['user_id']===null&&$entry['details']['reason']==='unknown_email');
 $out=callApi('POST','/api/auth/logout',null,$viewer);code('Выход',204,$out);
 check('Автор выхода сохранён',matching($manager,$out,'logout')['user_id']===3);
 code('Токен отозван',401,audit($viewer));
 code('Журнал только руководителю',403,audit($editor));code('Журнал требует авторизацию',401,callApi('GET','/api/audit/events'));
 $payload=['title'=>'Аудит мероприятия','venue_id'=>1,'category_id'=>1,'starts_at'=>'2027-07-01T10:00:00+03:00','ends_at'=>'2027-07-01T12:00:00+03:00','status'=>'planned','ticket_price'=>0];
 foreach(['events'=>['event',$payload,['status'=>'active']], 'venues'=>['venue',['name'=>'Аудит площадки','address'=>'Адрес','capacity'=>20],['capacity'=>30]], 'categories'=>['category',['name'=>'Аудит категории'],['description'=>'Описание']]] as $resource=>[$entity,$data,$change]){
  $created=callApi('POST',"/api/$resource",$data,$manager);code("POST $entity",201,$created);$id=$created['json']['id'];
  $log=matching($manager,$created,$entity.'_created');check("ID объекта $entity",$log['entity_id']===$id);
  $updated=callApi('PATCH',"/api/$resource/$id",$change,$manager);code("PATCH $entity",200,$updated);
  $log=matching($manager,$updated,$entity.'_updated');check("Изменённые поля $entity",$log['details']['changed']===array_keys($change));
  $deleted=callApi('DELETE',"/api/$resource/$id",null,$manager);code("DELETE $entity",204,$deleted);matching($manager,$deleted,$entity.'_deleted');
  $missing=callApi('DELETE',"/api/$resource/$id",null,$manager);code('Повтор DELETE',404,$missing);
  check('404 не создаёт запись',audit($manager,['request_id'=>hdr($missing,'X-Request-Id')])['json']===[]);
 }
 $invalid=callApi('POST','/api/events',['title'=>'x'],$manager);code('422 на неверные данные',422,$invalid);
 check('422 не создаёт запись',audit($manager,['request_id'=>hdr($invalid,'X-Request-Id')])['json']===[]);
 $debug=callApi('GET','/api/debug/error',null,$manager);code('Учебная ошибка',500,$debug);
 $log=matching($manager,$debug,'server_error');check('Данные ошибки',$log['details']['status']===500&&$log['details']['method']==='GET');
 $report=callApi('POST','/api/reports',null,$manager,null,['X-Queue-Mode: sync']);code('Экспорт',201,$report);matching($manager,$report,'report_requested');
 $download=callApi('GET','/api/reports/'.$report['json']['id'].'/download',null,$manager);code('CSV',200,$download);matching($manager,$download,'report_downloaded');
 Events::log('login','Проверка',['details'=>['PASSWORD'=>'hidden','nested'=>['Api-Key'=>'hidden','safe'=>['TOKEN'=>'hidden','value'=>1]]]]);
 $raw=db()->query("SELECT details FROM audit_events ORDER BY id DESC LIMIT 1")->fetchColumn();
 check('Вложенные секреты очищены',json_decode($raw,true)===['nested'=>['safe'=>['value'=>1]]]);
 $query=['type'=>'login','user_id'=>'2','from'=>gmdate('Y-m-d'),'to'=>gmdate('Y-m-d')];
 $filtered=audit($manager,$query);code('Совместимый фильтр',200,$filtered);
 check('Фильтры и LEFT JOIN',count($filtered['json'])===1&&$filtered['json'][0]['user_id']===2);
 $a=audit($manager,['sort'=>'time','limit'=>'2']);$b=audit($manager,['sort'=>'time','limit'=>'2','offset'=>'2']);
 check('Пагинация без пересечений',count($a['json'])===2&&count($b['json'])===2&&!array_intersect(array_column($a['json'],'id'),array_column($b['json'],'id')));
 check('Общее количество совпало',hdr($a,'X-Total-Count')===hdr($b,'X-Total-Count')&&(int)hdr($a,'X-Total-Count')===(int)db()->query('SELECT count(*) FROM audit_events')->fetchColumn());
 $desc=audit($manager,['sort'=>'-time','limit'=>'1']);
 check('Сортировка обратная',$desc['json'][0]['id']>$a['json'][0]['id']);
 foreach([['type'=>"login' OR 1=1"],['user_id'=>'x'],['from'=>'2026-02-30'],['from'=>'2026-02-02','to'=>'2026-02-01'],['sort'=>'id'],['limit'=>'0'],['offset'=>'-1'],['request_id'=>'x'],['type'=>['login']]] as $badQuery)code('Невалидный фильтр '.json_encode($badQuery),422,audit($manager,$badQuery));
 $data=Analytics::run();$total=(int)db()->query('SELECT count(*) FROM audit_events')->fetchColumn();
 check('Сумма типов',array_sum(array_column($data['by_type'],'total'))===$total);
 check('Сумма категорий',array_sum(array_column($data['by_category'],'total'))===$total);
 check('Доли категорий',abs(array_sum(array_column($data['by_category'],'percent'))-100)<0.03);
 check('Последние 14 дней',count($data['by_day'])===14);
 check('Свой запрос по часам',array_sum(array_column($data['by_hour'],'total'))===$total);
 // Имитируется недоступность только журнала, бизнес-таблицы работают.
 db()->exec('ALTER TABLE audit_events RENAME TO audit_events_test_hidden');
 try{$result=callApi('PATCH','/api/events/1',['description'=>'Запись при отказе журнала'],$manager);code('Отказ журнала не ломает PATCH',200,$result);}
 finally{db()->exec('ALTER TABLE audit_events_test_hidden RENAME TO audit_events');}
 printf("\nИтого: %d PASS, %d FAIL\n",$pass,$fail);exit($fail?1:0);
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(2);}
