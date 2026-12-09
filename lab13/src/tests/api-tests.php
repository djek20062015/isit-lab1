<?php
require dirname(__DIR__).'/app/bootstrap.php';
require __DIR__.'/http.php';
$base=rtrim($argv[1]??'http://127.0.0.1:8000','/');$pass=$fail=0;
function lookup(string $token,string $q,array $options=[],bool $fallback=false): array {
 return callApi('GET','/api/search?'.http_build_query(['q'=>$q]+$options),null,$token,null,$fallback?['X-Search-Mode: postgres']:[]);
}
function worker(): void {
 $flags=json_decode(getenv('LAB11_PHP_ARGS')?:'[]',true);
 $proc=proc_open([PHP_BINARY,...$flags,dirname(__DIR__).'/bin/worker.php','--queue=search','--until-empty'],[1=>STDOUT,2=>STDERR],$pipes);
 if(!is_resource($proc)||proc_close($proc)!==0)throw new RuntimeException('Ошибка воркера');
}
function hasId(array $r,int $id):bool{return in_array($id,array_column($r['json']['results']??[],'id'),true);}
try{
 $url='/'.Search::alias();
 check('OpenSearch 2.17',str_starts_with(Search::ping()['version']['number'],'2.17.'));
 check('Индекс содержит 7 документов',Search::request('GET',"$url/_count")['json']['count']===7);
 $map=Search::request('GET',"$url/_mapping")['json'];$props=reset($map)['mappings']['properties'];
 check('Русский анализатор',$props['title']['analyzer']==='russian'&&$props['description']['analyzer']==='russian');
 check('Статус keyword',$props['status']['type']==='keyword');
 check('Связь integer',$props['venue_id']['type']==='integer');
 $tokens=Search::request('POST',"$url/_analyze",['analyzer'=>'russian','text'=>'форма формы формой'])['json']['tokens'];
 check('Стемминг',count(array_unique(array_column($tokens,'token')))===1);
 $old=array_key_first(Search::request('GET','/_alias/'.Search::alias())['json']);
 check('Полная переиндексация',Search::reindexAll()===7);
 $new=Search::request('GET','/_alias/'.Search::alias())['json'];
 check('Псевдоним указывает на один новый индекс',count($new)===1&&!isset($new[$old]));
 check('Старый индекс удалён',Search::request('GET',"/$old",null,1,[404])['status']===404);
 $bad=Search::documents(id:1)[0];$bad['starts_at']='bad-date';
 try{Search::bulk(Search::alias(),[$bad]);check('Bulk проверяет ошибки',false);}catch(RuntimeException){check('Bulk проверяет ошибки',true);}
 $login=callApi('POST','/api/auth/login',['email'=>'anna@example.com','password'=>'123456']);$token=$login['json']['token'];
 code('Поиск требует авторизацию',401,callApi('GET','/api/search?q=test'));
 $r=lookup($token,'технологии');code('Поиск HTTP 200',200,$r);
 check('Словоформа',hasId($r,1));check('Основной движок',$r['json']['engine']==='opensearch'&&str_contains($r['headers'],'X-Search-Engine: opensearch'));
 check('Подсветка',str_contains(json_encode($r['json']['results'][0]['highlight']),'<mark>'));
 check('Опечатка',hasId(lookup($token,'технолгий'),1));
 check('Порядок слов',hasId(lookup($token,'данных базам'),4));
 check('Площадка',hasId(lookup($token,'Технопарк'),3));
 check('Описание',hasId(lookup($token,'интерфейсы'),5));
 check('Категория',hasId(lookup($token,'Образование'),4));
 $none=lookup($token,'абракадабра');check('Пустой результат 200',$none['status']===200&&$none['json']['total']===0&&isset($none['json']['message']));
 $r=lookup($token,'Технопарк',['venue_id'=>'3','status'=>'planned']);check('Комбинированный фильтр',$r['json']['total']===1&&hasId($r,3));
 $first=lookup($token,'Технопарк',['limit'=>'1']);$second=lookup($token,'Технопарк',['limit'=>'1','offset'=>'1']);
 check('Пагинация',$first['json']['total']===$second['json']['total']&&$first['json']['results'][0]['id']!==$second['json']['results'][0]['id']);
 foreach([['q'=>''],['q'=>'a','status'=>'bad'],['q'=>'a','limit'=>'0'],['q'=>'a','offset'=>'-1'],['q'=>'a','venue_id'=>'x'],['q'=>'a','offset'=>'9999','limit'=>'20'],['q'=>['a']]] as $query)
 code('Валидация '.json_encode($query),422,callApi('GET','/api/search?'.http_build_query($query),null,$token));
 $fallback=lookup($token,'Форум',['status'=>'planned'],true);check('Принудительный PostgreSQL',$fallback['json']['engine']==='postgres'&&hasId($fallback,1));
 $literal=lookup($token,'%',[],true);check('ILIKE экранирует шаблон',$literal['json']['total']===0);
 $log=db()->query("SELECT details FROM audit_events WHERE type='search' ORDER BY id DESC LIMIT 1")->fetchColumn();
 check('Поиск в журнале',json_decode($log,true)['engine']==='postgres'&&json_decode($log,true)['query']==='%');
 $payload=['title'=>'Проверка формы <script>alert(1)</script>','venue_id'=>1,'category_id'=>1,'starts_at'=>'2027-07-01T10:00:00+03:00','ends_at'=>'2027-07-01T12:00:00+03:00','status'=>'planned','ticket_price'=>0];
 $created=callApi('POST','/api/events',$payload,$token);code('Создание из приложения',201,$created);$id=$created['json']['id'];
 check('Задача ожидает в очереди search',(new Queue('search'))->stats()['ready']===1);
 check('До воркера документ отсутствует',Search::request('GET',"$url/_doc/$id",null,1,[404])['status']===404);
 worker();
 $r=lookup($token,'форма');check('После воркера документ находится',hasId($r,$id));
 $hit=array_values(array_filter($r['json']['results'],fn($x)=>$x['id']===$id))[0];
 $fragment=implode(' ',$hit['highlight']['title']);
 check('Подсветка безопасна',str_contains($fragment,'<mark>')&&!str_contains($fragment,'<script>')&&str_contains($fragment,'&lt;'));
 $updated=callApi('PATCH',"/api/events/$id",['title'=>'Уникальный калейдоскоп'],$token);code('Изменение названия',200,$updated);
 check('Отставание индекса',hasId(lookup($token,'форма'),$id)&&!hasId(lookup($token,'калейдоскоп'),$id));
 worker();check('Индекс догнал базу',!hasId(lookup($token,'форма'),$id)&&hasId(lookup($token,'калейдоскоп'),$id));
 $v=callApi('PATCH','/api/venues/1',['name'=>'Зал планетария'],$token);code('Переименование площадки',200,$v);
 worker();check('Новое название площадки находится',hasId(lookup($token,'планетарий'),$id));
 $c=callApi('PATCH','/api/categories/1',['name'=>'Астрономический клуб'],$token);code('Переименование категории',200,$c);
 worker();check('Новое название категории находится',hasId(lookup($token,'астрономический'),$id));
 $deleted=callApi('DELETE',"/api/events/$id",null,$token);code('Удаление мероприятия',204,$deleted);
 worker();check('Документ удалён',Search::request('GET',"$url/_doc/$id",null,1,[404])['status']===404);
 SearchIndexJob::handle(['event_id'=>$id]);check('Повтор удаления безопасен',!hasId(lookup($token,'калейдоскоп'),$id));
 // Controlled ranking fixture, same word in the title versus description.
 $payload['title']='Мозаика';$payload['description']='';$a=callApi('POST','/api/events',$payload,$token)['json']['id'];
 $payload['title']='Обсуждение';$payload['description']='Мозаика';$b=callApi('POST','/api/events',$payload,$token)['json']['id'];
 worker();$rank=lookup($token,'мозаика');check('Вес названия выше описания',$rank['json']['results'][0]['id']===$a&&hasId($rank,$b));
 printf("\nИтого: %d PASS, %d FAIL\n",$pass,$fail);exit($fail?1:0);
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(2);}
