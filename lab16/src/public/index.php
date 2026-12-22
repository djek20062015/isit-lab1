<?php
declare(strict_types=1);
$requestStart=hrtime(true);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Jobs/api.php';
require dirname(__DIR__).'/app/SearchApi.php';
require dirname(__DIR__).'/app/Ai/api.php';
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);$method=$_SERVER['REQUEST_METHOD']??'GET';
if(str_starts_with($path,'/api/')){
 Telemetry::register($requestStart,$method,$path);
 header('X-Request-Id: '.Events::requestId());
 try {
  $origin=$_SERVER['HTTP_ORIGIN']??'';
  $allowed=['http://localhost:5500','http://127.0.0.1:5500','http://localhost:8000','http://127.0.0.1:8000'];
  if(in_array($origin,$allowed,true)){header("Access-Control-Allow-Origin: $origin");header('Vary: Origin');header('Access-Control-Allow-Headers: Authorization, Content-Type');header('Access-Control-Expose-Headers: X-Request-Id, X-Total-Count, X-Cache, X-Job-Id, X-Search-Engine, X-AI-Cache, Retry-After, Location, X-Response-Time, X-DB-Queries');header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');}
  if($method==='OPTIONS')respond(null,204);
  if($path==='/api/auth/login'){
   if($method!=='POST')respond(['error'=>'Метод не поддерживается'],405,['Allow'=>'POST']);
   $b=body();$email=$b['email']??'';$pass=$b['password']??'';
   if(!is_string($email)||!is_string($pass)||$email===''||$pass==='')fail('Укажите email и пароль',422);
   $st=db()->prepare('SELECT * FROM users WHERE email=:email');$st->execute(['email'=>$email]);$u=$st->fetch();
   if(!$u||!password_verify($pass,$u['password_hash'])){
    Events::log('login_failed','Неудачный вход',['user_id'=>$u?(int)$u['id']:null,'details'=>['email'=>$email,'reason'=>$u?'wrong_password':'unknown_email']]);
    fail('Неверный email или пароль',401);
   }
   $token=bin2hex(random_bytes(32));$expiry=(new DateTimeImmutable('+2 hours'))->format(DateTimeInterface::ATOM);
   $st=db()->prepare('INSERT INTO auth_tokens(user_id,token_hash,expires_at) VALUES (:uid,:hash,:expires)');
   $st->execute(['uid'=>$u['id'],'hash'=>hash('sha256',$token),'expires'=>$expiry]);
   Events::log('login','Успешный вход',['user_id'=>(int)$u['id'],'details'=>['email'=>$u['email'],'role'=>$u['role']]]);
   respond(['token'=>$token,'expires_at'=>$expiry,'user'=>public_user($u)]);
  }
  $user=auth();
  Events::actor((int)$user['id']);
  if($path==='/api/audit/events'){
   role($user);
   if($method!=='GET')respond(['error'=>'Метод не поддерживается'],405,['Allow'=>'GET']);
   try{[$rows,$total]=EventRepository::search($_GET);}
   catch(InvalidArgumentException $e){fail($e->getMessage(),422);}
   respond($rows,200,['X-Total-Count'=>(string)$total]);
  }
  if($path==='/api/debug/error'&&$method==='GET'&&getenv('APP_DEBUG')==='1'){
   role($user);
   throw new RuntimeException('Учебная ошибка');
  }
  if($path==='/api/search')search_api($method);
  if(preg_match('#^/api/venues/(\d+)/events$#',$path,$venueMatch)){
   if($method!=='GET')respond(['error'=>'Метод не поддерживается'],405,['Allow'=>'GET']);
   $venueId=(int)$venueMatch[1];
   if(!row('venues',$venueId))fail('Площадка не найдена',404);
   $limit=filter_var($_GET['limit']??20,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
   $offset=filter_var($_GET['offset']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>1000000]]);
   if($limit===false||$offset===false)fail('Некорректная страница мероприятий',422);
   [$rows,$total]=EventRepository::forVenue($venueId,$limit,$offset);
   respond($rows,200,['X-Total-Count'=>(string)$total]);
  }
  aiRoutes($path,$method,$user);
  job_routes($path,$method,$user);
  if($path==='/api/auth/me'&&$method==='GET')respond(public_user($user));
  if($path==='/api/auth/logout'&&$method==='POST'){
   $token=substr($_SERVER['HTTP_AUTHORIZATION'],7);
   $st=db()->prepare('DELETE FROM auth_tokens WHERE token_hash=:hash');$st->execute(['hash'=>hash('sha256',$token)]);Events::log('logout','Выход из системы');respond(null,204);
  }
  if($path==='/api/auth/me'||$path==='/api/auth/logout')respond(['error'=>'Метод не поддерживается'],405,['Allow'=>$path==='/api/auth/me'?'GET':'POST']);
  if($path==='/api/reports/summary'){
   if($method!=='GET')respond(['error'=>'Метод не поддерживается'],405,['Allow'=>'GET']);
   $result=Cache::remember(fn()=>'report:summary:v'.cache_revision('report'),120,function(){
    $sql="SELECT v.id AS venue_id,v.name AS venue,COUNT(e.id)::integer AS event_count,COALESCE(SUM(e.ticket_price),0)::numeric(14,2) AS total_ticket_prices FROM venues v LEFT JOIN events e ON e.venue_id=v.id GROUP BY v.id,v.name ORDER BY event_count DESC,v.id";
    return db()->query($sql)->fetchAll();
   });
   respond($result,200,['X-Cache'=>Cache::status()]);
  }
  if(!preg_match('#^/api/(events|venues|categories)(?:/(\d+))?$#',$path,$m))fail('Адрес не найден',404);
  $resource=$m[1];$id=isset($m[2])?(int)$m[2]:null;
  $allowedMethods=$id===null?['GET','POST']:['GET','PUT','PATCH','DELETE'];
  if(!in_array($method,$allowedMethods,true))respond(['error'=>'Метод не поддерживается'],405,['Allow'=>implode(', ',$allowedMethods)]);
  if($method==='GET'){
   if($id!==null){
    $key=fn()=>"$resource:item:$id:v".cache_revision($resource);
    $r=Cache::remember($key,60,fn()=>row($resource,$id));
    if(!$r)fail('Запись не найдена',404);
    respond(clean_row($r),200,['X-Cache'=>Cache::status()]);
   }
   $where=[];$params=[];
   if($resource==='events'){
    foreach(['status','venue_id','category_id'] as $filter)if(isset($_GET[$filter])&&$_GET[$filter]!==''){$where[]="$filter=:$filter";$params[$filter]=$_GET[$filter];}
    if(isset($_GET['q'])&&$_GET['q']!==''){$where[]='title ILIKE :q';$params['q']='%'.$_GET['q'].'%';}
   }
   $sort=in_array($_GET['sort']??'', ['id','-id','starts_at','-starts_at','title','-title'],true)?$_GET['sort']:'-id';
   $col=ltrim($sort,'-');if($resource!=='events'&&!in_array($col,['id','title'],true))$col='id';
   if($resource!=='events'&&$col==='title')$col='name';
   $dir=str_starts_with($sort,'-')?'DESC':'ASC';
   $page=max(1,min(100000,(int)($_GET['page']??1)));$limit=max(1,min(100,(int)($_GET['limit']??50)));
   $sql="SELECT * FROM $resource".($where?' WHERE '.implode(' AND ',$where):'')." ORDER BY $col $dir".($col==='id'?'':', id DESC')." LIMIT $limit OFFSET ".(($page-1)*$limit);
   $key=fn()=>"$resource:list:v".cache_revision($resource).':'.md5(json_encode([$where,$params,$sort,$page,$limit]));
   $result=Cache::remember($key,$resource==='events'?60:300,function()use($sql,$params){$st=db()->prepare($sql);$st->execute($params);return array_map('clean_row',$st->fetchAll());});
   respond($result,200,['X-Cache'=>Cache::status()]);
  }
  if($method==='POST'||$method==='PUT'||$method==='PATCH'){
   if($resource==='events'){if($user['role']==='viewer')role($user);}else role($user);
   if($method==='POST'&&$id!==null)fail('Адрес не найден',404);
   $pdo=db();
   $pdo->beginTransaction();
   $old=null;
   if($id!==null){
    $locked=$pdo->prepare("SELECT * FROM $resource WHERE id=:id FOR UPDATE");
    $locked->execute(['id'=>$id]);
    $old=$locked->fetch();
    if(!$old)fail('Запись не найдена',404);
   }
   $b=body();$data=array_intersect_key($b,array_flip(fields($resource)));
   if($method==='POST'&&$resource==='events'){$data+=['status'=>'planned','ticket_price'=>0,'organizer_id'=>null,'description'=>null];}
   $data=$old?array_merge($old,$data):$data;
   $errors=validate($resource,$data);if($errors)fail('Ошибка проверки данных',422,$errors);
   $write=array_intersect_key($data,array_flip(fields($resource)));
   try{
    if($method==='POST'){
     $cols=array_keys($write);$place=array_map(fn($k)=>':'.$k,$cols);
     $sql="INSERT INTO $resource (".implode(',',$cols).") VALUES (".implode(',',$place).") RETURNING *";
     $st=db()->prepare($sql);$st->execute($write);$created=clean_row($st->fetch());$searchJob=stage_search($resource,(int)$created['id'],null,$created);$pdo->commit();if($searchJob)Jobs::afterCommit($searchJob);Events::mutation($resource,'created',$created);respond($created,201,['Location'=>"/api/$resource/".$created['id']]);
    }
    $sets=array_map(fn($k)=>"$k=:$k",array_keys($write));
    $st=db()->prepare("UPDATE $resource SET ".implode(',',$sets)." WHERE id=:row_id RETURNING *");
    $st->execute($write+['row_id'=>$id]);
    $updated=clean_row($st->fetch());
    $job=null;
    if($resource==='events'&&$old['status']!==$updated['status']){
     $job=Jobs::make('notification',[
      'event_id'=>$id,'title'=>$updated['title'],'old_status'=>$old['status'],
      'new_status'=>$updated['status'],'actor_id'=>(int)$user['id'],
     ]);
     if(!Jobs::sync())Jobs::stage($job);
    }
    $searchJob=stage_search($resource,$id,$old,$updated);
    $pdo->commit();
    if($searchJob)Jobs::afterCommit($searchJob);
    Events::mutation($resource,'updated',$updated,clean_row($old));
    $published=$job!==null&&Jobs::afterCommit($job);
    respond($updated,200,$published?['X-Job-Id'=>$job['id']]:[]);
   }catch(PDOException $e){db_failure($e);}
  }
  if($method==='DELETE'){
   role($user);
   try{$pdo=db();$pdo->beginTransaction();$st=$pdo->prepare("DELETE FROM $resource WHERE id=:id RETURNING *");$st->execute(['id'=>$id]);$deleted=$st->fetch();if(!$deleted)fail('Запись не найдена',404);$searchJob=stage_search($resource,$id,$deleted,null);$pdo->commit();if($searchJob)Jobs::afterCommit($searchJob);Events::mutation($resource,'deleted',$deleted);respond(null,204);}catch(PDOException $e){db_failure($e);}
  }
 }catch(PDOException $e){
  try{if(db()->inTransaction())db()->rollBack();}catch(Throwable){}
  error_log($e->getMessage());
  if(str_starts_with((string)$e->getCode(),'08')||str_contains(strtolower($e->getMessage()),'connection refused')||str_contains(strtolower($e->getMessage()),'could not connect')){Events::failure($e,$method,$path,503);fail('База данных недоступна',503);}
  Events::failure($e,$method,$path,500);fail('Ошибка базы данных',500);
 }catch(Throwable $e){try{if(db()->inTransaction())db()->rollBack();}catch(Throwable){}error_log($e->getMessage());Events::failure($e,$method,$path,500);fail('Внутренняя ошибка сервера',500);}
}
if($path==='/'||$path==='/client') {header('Location: /client/');exit;}
http_response_code(404);echo 'Not Found';
