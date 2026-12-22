<?php
require dirname(__DIR__).'/app/bootstrap.php';
$pg=db()->query('SELECT occurred_at::date::text AS day,count(*) AS total FROM audit_events GROUP BY day')->fetchAll();
$ch=ClickHouse::query('SELECT toString(toDate(occurred_at)) AS day,count() AS total FROM events GROUP BY day');
$a=array_column($pg,'total','day');$b=array_column($ch,'total','day');$days=array_unique(array_merge(array_keys($a),array_keys($b)));sort($days);$errors=0;
foreach($days as $day){$x=(int)($a[$day]??0);$y=(int)($b[$day]??0);$errors+=($x!==$y);echo "$day | $x | $y | ".($x-$y).PHP_EOL;}
echo "Дней с расхождениями: $errors\n";exit($errors?1:0);
