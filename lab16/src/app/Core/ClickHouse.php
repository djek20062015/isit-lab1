<?php
declare(strict_types=1);

final class ClickHouse
{
    public static function request(string $sql,array $params=[],?string $data=null,?string $database='analytics',int $timeout=30): string
    {
        $config=(require dirname(__DIR__,2).'/config/app.php')['clickhouse'];
        $urlParams=[];
        if($database!==null)$urlParams['database']=$database;
        foreach($params as $name=>$value)$urlParams['param_'.$name]=$value;
        if($data!==null)$urlParams['query']=$sql;
        $ch=curl_init($config['url'].'/?'.http_build_query($urlParams,'','&',PHP_QUERY_RFC3986));
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$data??$sql,CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT_MS=>1000,CURLOPT_TIMEOUT=>$timeout,
            CURLOPT_HTTPHEADER=>['X-ClickHouse-User: '.$config['user'],'X-ClickHouse-Key: '.$config['password'],'Content-Type: text/plain; charset=utf-8']]);
        $raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$error=curl_error($ch);curl_close($ch);
        if($raw===false||in_array($status,[502,503,504],true))throw new RuntimeException('ClickHouse недоступен: '.$error,503);
        if($status!==200)throw new RuntimeException('ClickHouse HTTP '.$status.': '.substr($raw,0,1000),$status);
        return $raw;
    }

    public static function query(string $sql,array $params=[],string $database='analytics'): array
    {
        $raw=trim(self::request(rtrim(trim($sql),';').' FORMAT JSONEachRow',$params,database:$database));
        if($raw==='')return [];
        return array_map(fn($line)=>json_decode($line,true,512,JSON_THROW_ON_ERROR),explode("\n",$raw));
    }

    public static function insert(array $rows,string $table='events'): void
    {
        if(!$rows)return;
        if(!in_array($table,['events','events_big','events_check'],true))throw new InvalidArgumentException('Недопустимая таблица');
        $data=implode("\n",array_map(fn($row)=>json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),$rows))."\n";
        self::request("INSERT INTO $table FORMAT JSONEachRow",data:$data,timeout:60);
    }

    public static function init(): void
    {
        self::request('CREATE DATABASE IF NOT EXISTS analytics',database:null);
        self::request(file_get_contents(dirname(__DIR__,2).'/sql/clickhouse-schema.sql'));
    }
}
