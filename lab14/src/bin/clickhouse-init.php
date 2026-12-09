<?php
require dirname(__DIR__).'/app/bootstrap.php';
try{
 ClickHouse::init();
 if(in_array('--recreate',$argv,true))EventsExportJob::reset();
 echo "База analytics, таблица events готовы\n";
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
