<?php
require dirname(__DIR__).'/app/bootstrap.php';
try{
 $start=hrtime(true);$count=Search::reindexAll();$seconds=(hrtime(true)-$start)/1e9;
 printf("Проиндексировано мероприятий: %d; %.3f с; %.1f документов/с\n",$count,$seconds,$count/max($seconds,0.000001));
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(1);}
