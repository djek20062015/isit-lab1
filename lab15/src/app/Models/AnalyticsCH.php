<?php
declare(strict_types=1);
final class AnalyticsCH {
 public static function queries():array {
  $sql=file_get_contents(dirname(__DIR__,2).'/sql/clickhouse-analytics.sql');
  preg_match_all('/^-- @query (\w+)\s*\n(.*?)(?=^-- @query |\z)/ms',$sql,$matches,PREG_SET_ORDER);
  return array_column($matches,2,1);
 }
 public static function run():array {
  $result=[];foreach(self::queries() as $name=>$sql)$result[$name]=ClickHouse::query($sql);return $result;
 }
}
