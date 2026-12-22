<?php
declare(strict_types=1);

final class EventRepository
{
    public static function forVenue(int $venueId,int $limit,int $offset): array
    {
        $pdo=db();
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $count=$pdo->prepare('SELECT count(*) FROM events WHERE venue_id=:venue');
            $count->execute(['venue'=>$venueId]);
            $total=(int)$count->fetchColumn();
            $page=$pdo->prepare('SELECT * FROM events WHERE venue_id=:venue ORDER BY starts_at,id DESC LIMIT :limit OFFSET :offset');
            $page->bindValue('venue',$venueId,PDO::PARAM_INT);
            $page->bindValue('limit',$limit,PDO::PARAM_INT);
            $page->bindValue('offset',$offset,PDO::PARAM_INT);
            $page->execute();
            $rows=array_map('clean_row',$page->fetchAll());
            $pdo->commit();
            return [$rows,$total];
        } catch(Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function search(array $input): array
    {
        $types = Events::TYPES;
        $allowed = ['type','user_id','from','to','sort','limit','offset','request_id','category'];
        foreach ($input as $key=>$value) {
            if (!in_array($key,$allowed,true) || !is_string($value)) {
                throw new InvalidArgumentException('Недопустимый параметр: '.$key);
            }
        }
        if (isset($input['type']) && !isset($types[$input['type']])) throw new InvalidArgumentException('Неизвестный тип');
        if (isset($input['category']) && !in_array($input['category'],['auth','data','system','search','ai'],true)) throw new InvalidArgumentException('Неизвестная категория');
        $sort = $input['sort'] ?? '-time';
        if (!in_array($sort,['time','-time'],true)) throw new InvalidArgumentException('Неверная сортировка');
        $limit = self::integer($input['limit'] ?? '50',1,100);
        $offset = self::integer($input['offset'] ?? '0',0,2147483647);
        if (isset($input['user_id'])) self::integer($input['user_id'],1,2147483647);
        if (isset($input['request_id']) && !preg_match('/^[a-f0-9]{16}$/D',$input['request_id'])) throw new InvalidArgumentException('Неверный request_id');
        foreach (['from','to'] as $key) {
            if (isset($input[$key])) {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d',$input[$key]);
                if (!$date || $date->format('Y-m-d')!==$input[$key] || substr($input[$key],0,4)==='0000') throw new InvalidArgumentException('Неверная дата: '.$key);
            }
        }
        if (isset($input['from'],$input['to']) && $input['from']>$input['to']) throw new InvalidArgumentException('Неверный период');
        [$where,$params] = self::buildWhere($input);
        $direction = $sort==='time'?'ASC':'DESC';
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $count = $pdo->prepare('SELECT count(*) FROM audit_events e '.$where);
            $count->execute($params);
            $total = (int)$count->fetchColumn();
            $query = $pdo->prepare("SELECT e.*, u.name AS user_name FROM audit_events e LEFT JOIN users u ON u.id=e.user_id $where ORDER BY e.occurred_at $direction,e.id $direction LIMIT $limit OFFSET $offset");
            $query->execute($params);
            $rows = $query->fetchAll();
            foreach ($rows as &$row) $row['details'] = json_decode($row['details'],false,512,JSON_THROW_ON_ERROR);
            $pdo->commit();
            return [$rows,$total];
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    private static function integer(string $value,int $min,int $max): int
    {
        $number = filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
        if ($number===false) throw new InvalidArgumentException('Неверный целочисленный параметр');
        return $number;
    }

    private static function buildWhere(array $input): array
    {
        $clauses = []; $params = [];
        foreach (['type','category','user_id','request_id'] as $key) {
            if (isset($input[$key])) {
                $clauses[] = "e.$key=:$key";
                $params[$key] = $input[$key];
            }
        }
        if (isset($input['from'])) {
            $clauses[] = "e.occurred_at >= (CAST(:from AS date)::timestamp AT TIME ZONE 'UTC')";
            $params['from'] = $input['from'];
        }
        if (isset($input['to'])) {
            $clauses[] = "e.occurred_at < ((CAST(:to AS date)+1)::timestamp AT TIME ZONE 'UTC')";
            $params['to'] = $input['to'];
        }
        return [$clauses?'WHERE '.implode(' AND ',$clauses):'', $params];
    }
}
