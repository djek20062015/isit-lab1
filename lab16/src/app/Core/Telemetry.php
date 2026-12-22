<?php
declare(strict_types=1);

final class Telemetry
{
    public static int $queries = 0;

    public static function register(int $start, string $method, string $path): void
    {
        header_register_callback(static function() use ($start,$method,$path): void {
            $ms=(hrtime(true)-$start)/1e6;
            header('X-Response-Time: '.number_format($ms,3,'.','').' ms');
            header('X-DB-Queries: '.self::$queries);
            $threshold=(float)(getenv('SLOW_MS')?:200);
            if ($ms >= $threshold) {
                error_log(sprintf('МЕДЛЕННЫЙ ЗАПРОС %s %s %.2f ms; SQL %d',$method,$path,$ms,self::$queries));
            }
        });
    }
}
final class MeasuredStatement extends PDOStatement
{
    public function execute(?array $params=null): bool
    {
        Telemetry::$queries++;
        return parent::execute($params);
    }
}
final class MeasuredPdo extends PDO
{
    public function exec(string $statement): int|false
    {
        Telemetry::$queries++;
        return parent::exec($statement);
    }
    public function query(string $query, ?int $fetchMode=null,mixed ...$fetchModeArgs): PDOStatement|false
    {
        Telemetry::$queries++;
        return $fetchMode===null ? parent::query($query) : parent::query($query,$fetchMode,...$fetchModeArgs);
    }
}
