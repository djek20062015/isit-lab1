<?php
declare(strict_types=1);

final class Search
{
    public static function alias(): string
    {
        return (require dirname(__DIR__,2).'/config/app.php')['search']['alias'];
    }
    public static function request(string $method,string $path,array|string|null $body=null,int $timeout=1,array $accepted=[]): array
    {
        $url=(require dirname(__DIR__,2).'/config/app.php')['search']['url'];
        $ch=curl_init($url.$path);
        $headers=['Accept: application/json','Content-Type: '.(is_string($body)?'application/x-ndjson':'application/json')];
        curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT_MS=>1000,CURLOPT_TIMEOUT_MS=>$timeout*1000]);
        if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,is_array($body)?json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE):$body);
        $raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$error=curl_error($ch);curl_close($ch);
        if($raw===false||in_array($status,[502,503,504],true))throw new RuntimeException('OpenSearch недоступен: '.$error,503);
        $json=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(($status<200||$status>=300)&&!in_array($status,$accepted,true))
            throw new RuntimeException("OpenSearch HTTP $status: ".substr($raw,0,500),$status);
        return ['status'=>$status,'json'=>$json];
    }
    public static function ping(): array {return self::request('GET','/')['json'];}
    public static function mapping(): array
    {
        $text=['type'=>'text','analyzer'=>'russian'];
        return ['settings'=>['number_of_shards'=>1,'number_of_replicas'=>0],
            'mappings'=>['dynamic'=>'strict','properties'=>[
                'id'=>['type'=>'integer'],'title'=>$text,'description'=>$text,'venue_title'=>$text,'category_title'=>$text,
                'status'=>['type'=>'keyword'],'venue_id'=>['type'=>'integer'],'category_id'=>['type'=>'integer'],
                'starts_at'=>['type'=>'date'],'ends_at'=>['type'=>'date'],
            ]]];
    }
    public static function documents(int $after=0,?int $venue=null,?int $category=null,?int $id=null): array
    {
        $where=['e.id>:after'];$params=['after'=>$after];
        foreach(['venue_id'=>$venue,'category_id'=>$category,'id'=>$id] as $field=>$value){
            if($value!==null){$where[]="e.$field=:$field";$params[$field]=$value;}
        }
        $sql="SELECT e.id,e.title,coalesce(e.description,'') AS description,v.name AS venue_title,c.name AS category_title,
              e.status,e.venue_id,e.category_id,e.starts_at,e.ends_at FROM events e
              JOIN venues v ON v.id=e.venue_id JOIN categories c ON c.id=e.category_id WHERE ".implode(' AND ',$where).' ORDER BY e.id LIMIT 1000';
        $stmt=db()->prepare($sql);$stmt->execute($params);$rows=$stmt->fetchAll();
        foreach($rows as &$row)foreach(['starts_at','ends_at'] as $field)$row[$field]=(new DateTimeImmutable($row[$field]))->format(DATE_ATOM);
        return $rows;
    }
    public static function bulk(string $index,array $docs): void
    {
        if(!$docs)return;
        $lines=[];
        foreach($docs as $doc){
            $lines[]=json_encode(['index'=>['_id'=>(string)$doc['id']]],JSON_THROW_ON_ERROR);
            $lines[]=json_encode($doc,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        }
        $result=self::request('POST',"/$index/_bulk".($index===self::alias()?'?require_alias=true':''),implode("\n",$lines)."\n",60)['json'];
        if(($result['errors']??true)===true){
            foreach($result['items']??[] as $item){
                if(isset($item['index']['error']))throw new RuntimeException('Ошибка bulk: '.json_encode($item['index']['error'],JSON_UNESCAPED_UNICODE));
            }
            throw new RuntimeException('Ошибка bulk');
        }
    }
    public static function locked(callable $callback): mixed
    {
        db()->query('SELECT pg_advisory_lock(130013)');
        try{return $callback();}finally{db()->query('SELECT pg_advisory_unlock(130013)');}
    }
    public static function reindexAll(): int
    {
        return self::locked(function(){
            $alias=self::alias();$index=$alias.'_v'.gmdate('YmdHis').'_'.bin2hex(random_bytes(4));
            self::request('PUT',"/$index",self::mapping(),30);
            $switched=false;
            try{
                $pdo=db();$pdo->beginTransaction();$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                try{
                    $after=0;$count=0;
                    while($docs=self::documents($after)){
                        self::bulk($index,$docs);$count+=count($docs);$after=end($docs)['id'];
                    }
                    $pdo->commit();
                }catch(Throwable $error){$pdo->rollBack();throw $error;}
                self::request('POST',"/$index/_refresh",null,60);
                $old=self::request('GET',"/_alias/$alias",null,10,[404]);
                $previous=$old['status']===404?[]:array_keys($old['json']);
                $actions=[];
                foreach($previous as $name)$actions[]=['remove'=>['index'=>$name,'alias'=>$alias]];
                $actions[]=['add'=>['index'=>$index,'alias'=>$alias,'is_write_index'=>true]];
                self::request('POST','/_aliases',['actions'=>$actions],30);
                $switched=true;
                foreach($previous as $name){
                    if(str_starts_with($name,$alias.'_v'))self::request('DELETE',"/$name",null,30);
                }
                return $count;
            }catch(Throwable $error){
                // A lost alias-switch response can still mean success; inspect before removing.
                if(!$switched){
                    try{
                        $active=self::request('GET',"/_alias/$alias",null,10,[404]);
                        if(!isset($active['json'][$index]))self::request('DELETE',"/$index",null,30,[404]);
                    }catch(Throwable){}
                }
                throw $error;
            }
        });
    }
    public static function indexDocument(array $doc): void
    {
        self::request('PUT','/'.self::alias().'/_doc/'.$doc['id'].'?refresh=wait_for&require_alias=true',$doc,15);
    }
    public static function deleteDocument(int $id): void
    {
        $result=self::request('DELETE','/'.self::alias()."/_doc/$id?refresh=wait_for",null,15,[404]);
        if($result['status']===404&&($result['json']['result']??'')!=='not_found')throw new RuntimeException('Индекс отсутствует',404);
    }
    public static function search(string $q,array $options): array
    {
        $filter=[];
        foreach(['status','venue_id','category_id'] as $key)if(isset($options[$key]))$filter[]=['term'=>[$key=>$options[$key]]];
        $query=['from'=>$options['offset'],'size'=>$options['limit'],'track_total_hits'=>true,
            'query'=>['bool'=>['must'=>[['multi_match'=>['query'=>$q,'fields'=>['title^3','venue_title^2','category_title^2','description'],'fuzziness'=>'AUTO','operator'=>'and','type'=>'best_fields']]],'filter'=>$filter]],
            'highlight'=>['encoder'=>'html','pre_tags'=>['<mark>'],'post_tags'=>['</mark>'],
                'fields'=>['title'=>(object)[],'description'=>(object)[],'venue_title'=>(object)[],'category_title'=>(object)[]]],
            'sort'=>[['_score'=>'desc'],['id'=>'asc']]];
        $response=self::request('POST','/'.self::alias().'/_search',$query)['json'];
        $results=[];
        foreach($response['hits']['hits'] as $hit)$results[]=$hit['_source']+['score'=>$hit['_score'],'highlight'=>$hit['highlight']??(object)[]];
        return ['total'=>$response['hits']['total']['value'],'results'=>$results];
    }
}
