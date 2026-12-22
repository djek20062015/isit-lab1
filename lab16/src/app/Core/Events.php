<?php
declare(strict_types=1);

final class Events
{
    public const TYPES = [
        'ai_request'=>'ai', 'search'=>'search', 'login'=>'auth', 'logout'=>'auth', 'login_failed'=>'auth',
        'event_created'=>'data', 'event_updated'=>'data', 'event_deleted'=>'data',
        'venue_created'=>'data', 'venue_updated'=>'data', 'venue_deleted'=>'data',
        'category_created'=>'data', 'category_updated'=>'data', 'category_deleted'=>'data',
        'report_requested'=>'data', 'report_downloaded'=>'data', 'server_error'=>'system',
    ];
    private static ?string $requestId = null;
    private static ?int $actor = null;

    public static function requestId(): string
    {
        return self::$requestId ??= bin2hex(random_bytes(8));
    }

    public static function actor(?int $id): void
    {
        self::$actor = $id;
    }

    public static function clean(array $details): array
    {
        $result = [];
        foreach ($details as $key => $value) {
            $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', (string)$key));
            if (preg_match('/password|passwd|passphrase|token|secret|authorization|cookie|apikey|credential|privatekey/', $normalized)) {
                continue;
            }
            $result[$key] = is_array($value) ? self::clean($value) : $value;
        }
        return $result;
    }

    public static function log(string $type, string $description, array $context = []): void
    {
        try {
            if (!isset(self::TYPES[$type])) {
                throw new InvalidArgumentException('Неизвестный тип события');
            }
            $ip = $_SERVER['REMOTE_ADDR'] ?? null;
            $details = self::clean($context['details'] ?? []);
            if ($type === 'ai_request') {
                foreach (['input_tokens','output_tokens'] as $metric) {
                    $count = $context['details'][$metric] ?? null;
                    if (is_int($count) && $count >= 0) $details[$metric] = $count;
                }
            }
            $sql = 'INSERT INTO audit_events(type,category,user_id,entity_type,entity_id,description,details,ip,request_id)
                    VALUES (:type,:category,:user_id,:entity_type,:entity_id,:description,CAST(:details AS jsonb),:ip,:request_id)';
            db()->prepare($sql)->execute([
                'type'=>$type, 'category'=>self::TYPES[$type],
                'user_id'=>array_key_exists('user_id',$context) ? $context['user_id'] : self::$actor,
                'entity_type'=>$context['entity_type'] ?? null, 'entity_id'=>$context['entity_id'] ?? null,
                'description'=>$description,
                'details'=>json_encode((object)$details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE),
                'ip'=>$ip && filter_var($ip,FILTER_VALIDATE_IP) ? $ip : null,
                'request_id'=>self::requestId(),
            ]);
            if(getenv('CLICKHOUSE_ENABLED')!=='0')self::scheduleExport();
        } catch (Throwable $error) {
            error_log('Журнал событий: не удалось записать ' . $type . ' (' . get_class($error) . ')');
        }
    }

    public static function scheduleExport(): void
    {
        try {
            $queue = new Queue('analytics');
            $redis = $queue->redis();
            $key = EventsExportJob::scheduledKey();
            $token = bin2hex(random_bytes(8));
            if (!$redis->set($key,$token,['nx','ex'=>60])) return;
            try {
                $job = Jobs::make('events_export',['schedule_token'=>$token]);
                $queue->push(Jobs::encode($job));
            } catch (Throwable $error) {
                EventsExportJob::release($redis,$key,$token);
                throw $error;
            }
        } catch (Throwable $error) {
            error_log('Выгрузка отложена: '.get_class($error));
        }
    }

    public static function mutation(string $resource, string $action, array $record, ?array $old = null): void
    {
        $entity = ['events'=>'event','venues'=>'venue','categories'=>'category'][$resource];
        $details = ['name'=>$record['title'] ?? $record['name']];
        if ($resource === 'events') {
            $details['venue_id'] = $record['venue_id'];
            $details['category_id'] = $record['category_id'];
        }
        if ($old !== null) {
            $details['changed'] = array_values(array_filter(fields($resource),
                fn($field)=>($record[$field] ?? null)!==($old[$field] ?? null)));
            if ($resource === 'events' && $record['status'] !== $old['status']) {
                $details['status'] = [$old['status'],$record['status']];
            }
        }
        self::log($entity.'_'.$action, "Объект $entity №".$record['id'].": $action", [
            'entity_type'=>$entity,'entity_id'=>$record['id'],'details'=>$details,
        ]);
    }

    public static function failure(Throwable $error, string $method, string $path, int $status): void
    {
        self::log('server_error','Ошибка обработки запроса', ['details'=>[
            'exception'=>get_class($error),'file'=>basename($error->getFile()),'line'=>$error->getLine(),
            'method'=>$method,'path'=>$path,'status'=>$status,
        ]]);
    }
}
