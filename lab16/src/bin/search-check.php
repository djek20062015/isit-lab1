<?php
require dirname(__DIR__).'/app/bootstrap.php';
try{
 $info=Search::ping();$health=Search::request('GET','/_cluster/health')['json'];
 echo 'OpenSearch отвечает: версия '.$info['version']['number'].'; кластер '.$health['status'].PHP_EOL;
 $result=Search::request('GET','/'.Search::alias().'/_count',null,1,[404]);
 echo $result['status']===404?"Индекс ещё не создан\n":'Документов: '.$result['json']['count'].PHP_EOL;
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(1);}
