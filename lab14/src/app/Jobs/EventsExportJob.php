<?php
declare(strict_types=1);

final class EventsExportJob
{
    private const LOCK = 140014;
    public static function scheduledKey(): string
    {
        return (getenv('QUEUE_PREFIX') ?: 'eventapp14:queue:').'export:scheduled';
    }
    public static function release(Redis $redis,string $key,string $token): void
    {
        $redis->eval("if redis.call('GET',KEYS[1])==ARGV[1] then return redis.call('DEL',KEYS[1]) end return 0",[$key,$token],1);
    }
    public static function pending(): int {return (int)db()->query('SELECT count(*) FROM analytics_outbox')->fetchColumn();}
    public static function handle(array $payload): void
    {
        try{
            $redis=(new Queue('analytics'))->redis();
            self::release($redis,self::scheduledKey(),$payload['schedule_token']??'');
            echo 'Перенесено в ClickHouse: '.self::exportAll().PHP_EOL;
        }catch(RuntimeException $error){
            if($error->getCode()!==503)throw $error;
            error_log('Выгрузка отложена: ClickHouse недоступен');
        }
    }
    public static function locked(callable $callback): mixed
    {
        // PostgreSQL session lock has no expiring lease; released automatically on process death.
        db()->query('SELECT pg_advisory_lock('.self::LOCK.')');
        try{return $callback();}finally{db()->query('SELECT pg_advisory_unlock('.self::LOCK.')');}
    }
    public static function exportBatch(): int
    {
        $size=(require dirname(__DIR__,2).'/config/app.php')['clickhouse']['batch'];
        $sql="SELECT e.id,to_char(e.occurred_at AT TIME ZONE 'UTC','YYYY-MM-DD HH24:MI:SS.MS') AS occurred_at,
              e.type,e.category,coalesce(e.user_id,0) AS user_id,coalesce(u.name,'') AS user_name,
              coalesce(u.role,'') AS user_role,coalesce(e.entity_type,'') AS entity_type,
              coalesce(e.entity_id,0) AS entity_id,e.description,e.details::text AS details,
              coalesce(host(e.ip),'') AS ip,e.request_id
              FROM analytics_outbox o JOIN audit_events e ON e.id=o.event_id LEFT JOIN users u ON u.id=e.user_id
              ORDER BY e.id LIMIT $size";
        $rows=db()->query($sql)->fetchAll();if(!$rows)return 0;
        $ids=array_map(fn($row)=>(int)$row['id'],$rows);
        // Existing IDs handle ambiguous HTTP outcomes and a crash after insertion but before acknowledgement.
        $existing=ClickHouse::query('SELECT id FROM events WHERE id IN {ids:Array(UInt64)}',['ids'=>'['.implode(',',$ids).']']);
        $seen=array_fill_keys(array_column($existing,'id'),true);
        $fresh=array_values(array_filter($rows,fn($row)=>!isset($seen[$row['id']])));
        ClickHouse::insert($fresh);
        $stmt=db()->prepare('DELETE FROM analytics_outbox WHERE event_id = ANY(CAST(:ids AS bigint[]))');
        $stmt->execute(['ids'=>'{'.implode(',',$ids).'}']);
        return count($rows);
    }
    public static function exportAll(): int
    {
        return self::locked(function(){
            ClickHouse::init();
            $count=0;while($n=self::exportBatch())$count+=$n;return $count;
        });
    }
    public static function reset(): void
    {
        self::locked(function(){
            ClickHouse::init();
            ClickHouse::request('TRUNCATE TABLE events');
            db()->exec('INSERT INTO analytics_outbox(event_id) SELECT id FROM audit_events ON CONFLICT DO NOTHING');
        });
    }
}
