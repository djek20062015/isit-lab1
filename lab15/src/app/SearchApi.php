<?php
declare(strict_types=1);

function stage_search(string $resource,int $id,?array $old,?array $new): ?array
{
    if(getenv('SEARCH_ENABLED')==='0')return null;
    $key=match($resource){'events'=>'event_id','venues'=>'venue_id','categories'=>'category_id'};
    if($resource!=='events'&&($old===null||$new===null||$old['name']===$new['name']))return null;
    $job=Jobs::make('search_index',[$key=>$id]);Jobs::stage($job);return $job;
}

function search_options(array $query): array
{
    $options=[];
    foreach($query as $key=>$value){
        if(!in_array($key,['q','status','venue_id','category_id','limit','offset'],true)||!is_string($value))
            throw new InvalidArgumentException('Неверный параметр');
    }
    $q=trim($query['q']??'');
    if($q===''||mb_strlen($q)>300)throw new InvalidArgumentException('Запрос: от 1 до 300 символов');
    if(isset($query['status'])){
        if(!in_array($query['status'],['planned','active','completed','cancelled'],true))throw new InvalidArgumentException('Неверный статус');
        $options['status']=$query['status'];
    }
    foreach(['venue_id','category_id','limit','offset'] as $key){
        $default=match($key){'limit'=>'20','offset'=>'0',default=>null};
        $value=$query[$key]??$default;if($value===null)continue;
        $int=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$key==='offset'?0:1,'max_range'=>match($key){'limit'=>100,'offset'=>9999,default=>2147483647}]]);
        if($int===false)throw new InvalidArgumentException("Неверный $key");
        $options[$key]=$int;
    }
    if($options['offset']+$options['limit']>10000)throw new InvalidArgumentException('Предел окна поиска: 10000');
    return [$q,$options];
}
function search_postgres(string $q,array $options): array
{
    $params=['q'=>'%'.strtr($q,['\\'=>'\\\\','%'=>'\\%','_'=>'\\_']).'%'];
    $where=['e.title ILIKE :q'];
    foreach(['status','venue_id','category_id'] as $key)if(isset($options[$key])){$where[]="e.$key=:$key";$params[$key]=$options[$key];}
    $sql=' FROM events e JOIN venues v ON v.id=e.venue_id JOIN categories c ON c.id=e.category_id WHERE '.implode(' AND ',$where);
    $pdo=db();$pdo->beginTransaction();
    try{
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $stmt=$pdo->prepare('SELECT count(*)'.$sql);$stmt->execute($params);$total=(int)$stmt->fetchColumn();
        $stmt=$pdo->prepare("SELECT e.id,e.title,coalesce(e.description,'') AS description,v.name AS venue_title,c.name AS category_title,e.status,e.venue_id,e.category_id,e.starts_at,e.ends_at".$sql.' ORDER BY e.id ASC LIMIT '.$options['limit'].' OFFSET '.$options['offset']);
        $stmt->execute($params);$results=[];
        foreach($stmt->fetchAll() as $row)$results[]=$row+['score'=>null,'highlight'=>(object)[]];
        $pdo->commit();return ['total'=>$total,'results'=>$results];
    }catch(Throwable $error){$pdo->rollBack();throw $error;}
}
function search_api(string $method): never
{
    if($method!=='GET')respond(['error'=>'Метод не поддерживается'],405,['Allow'=>'GET']);
    try{[$q,$options]=search_options($_GET);}catch(InvalidArgumentException $error){fail($error->getMessage(),422);}
    $start=hrtime(true);$engine='opensearch';
    try{
        if(getenv('SEARCH_ENABLED')==='0'||(getenv('APP_DEBUG')==='1'&&($_SERVER['HTTP_X_SEARCH_MODE']??'')==='postgres'))throw new RuntimeException('Режим сравнения',503);
        $result=Search::search($q,$options);
    }catch(RuntimeException $error){
        if($error->getCode()!==503)throw $error;
        $engine='postgres';$result=search_postgres($q,$options);
    }
    $result['engine']=$engine;$result['took_ms']=round((hrtime(true)-$start)/1e6,3);
    if(!$result['total'])$result['message']='Ничего не найдено';
    Events::log('search','Поиск мероприятий',['details'=>['query'=>mb_substr($q,0,150),'found'=>$result['total'],'took_ms'=>$result['took_ms'],'engine'=>$engine]]);
    respond($result,200,['X-Search-Engine'=>$engine]);
}
