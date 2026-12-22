<?php
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Models/Analytics.php';
$result=Analytics::run();
if(in_array('--json',$argv,true)){echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;exit;}
foreach($result as $name=>$rows){
    echo "\n=== $name ===\n";
    if(!$rows){echo "(нет результатов)\n";continue;}
    echo implode(' | ',array_keys($rows[0])).PHP_EOL;
    foreach($rows as $row)echo implode(' | ',$row).PHP_EOL;
}
