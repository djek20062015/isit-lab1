<?php
declare(strict_types=1);
final class Analytics {
    public static function run(): array {
        $sql=file_get_contents(dirname(__DIR__,2).'/sql/analytics.sql');
        preg_match_all('/^-- @query (\w+)\s*\n(.*?)(?=^-- @query |\z)/ms',$sql,$matches,PREG_SET_ORDER);
        $result=[];
        foreach($matches as $match)$result[$match[1]]=db()->query(trim($match[2]))->fetchAll();
        return $result;
    }
}
