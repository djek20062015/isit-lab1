<?php
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/Models/AnalyticsCH.php';
try{
 $queries=AnalyticsCH::queries();$only=null;
 foreach($argv as $arg)if(str_starts_with($arg,'--only='))$only=substr($arg,7);
 if($only!==null){
  $keys=array_keys($queries);$key=ctype_digit($only)?($keys[(int)$only]??null):$only;
  if(!isset($queries[$key]))throw new InvalidArgumentException('Неизвестный запрос');
  $queries=[$key=>$queries[$key]];
 }
 $data=[];foreach($queries as $name=>$sql)$data[$name]=ClickHouse::query($sql);
 if(in_array('--json',$argv,true)){echo json_encode($data,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;exit;}
 foreach($data as $name=>$rows){
  echo "\n=== $name ===\n";
  if(!$rows){echo "(нет результатов)\n";continue;}
  echo implode(' | ',array_keys($rows[0])).PHP_EOL;
  foreach($rows as $row)echo implode(' | ',$row).PHP_EOL;
 }
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(1);}
