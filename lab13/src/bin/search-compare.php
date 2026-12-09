<?php
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/SearchApi.php';
$scenarios=['технологии','технолгий','данных базам','Конференция по дизайну','Технопарк','интерфейсы','абракадабра'];
$all=[];
foreach($scenarios as $q){
 $options=['limit'=>20,'offset'=>0];$modes=['postgres'=>fn()=>search_postgres($q,$options),'opensearch'=>fn()=>Search::search($q,$options)];
 $row=['query'=>$q];
 foreach($modes as $name=>$call){
  $call();$samples=[];
  for($i=0;$i<5;$i++){$start=hrtime(true);$result=$call();$samples[]=(hrtime(true)-$start)/1e6;}
  $row[$name]=['total'=>$result['total'],'mean_ms'=>round(array_sum($samples)/count($samples),3),'samples_ms'=>$samples];
 }
 $all[]=$row;
}
if(in_array('--json',$argv,true)){echo json_encode($all,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;exit;}
echo "Запрос | ILIKE (найдено / мс) | OpenSearch (найдено / мс)\n";
foreach($all as $row)printf("%s | %d / %.3f | %d / %.3f\n",$row['query'],$row['postgres']['total'],$row['postgres']['mean_ms'],$row['opensearch']['total'],$row['opensearch']['mean_ms']);
