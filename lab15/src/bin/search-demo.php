<?php
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/SearchApi.php';
try{
 [$q,$options]=search_options(['q'=>$argv[1]??'']);
 echo json_encode(Search::search($q,$options),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(1);}
