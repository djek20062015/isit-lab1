<?php
declare(strict_types=1);
$root=rtrim(getenv('GRAFANA_URL')?:'http://127.0.0.1:'.(getenv('GRAFANA_PORT')?:'3000'),'/');
function grafana(string $path,?array $data=null):array{
 global $root;
 $ch=curl_init($root.$path);
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>40,CURLOPT_USERPWD=>(getenv('GRAFANA_USER')?:'admin').':'.(getenv('GRAFANA_PASSWORD')?:'admin'),CURLOPT_HTTPHEADER=>['Content-Type: application/json']]);
 if($data!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($data,JSON_THROW_ON_ERROR));
 $raw=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
 if($raw===false||$code!==200)throw new RuntimeException("Grafana HTTP $code: $raw");
 return json_decode($raw,true,512,JSON_THROW_ON_ERROR);
}
try{
 $dashboard=grafana('/api/dashboards/uid/eventmanager-events')['dashboard'];
 $now=(int)(microtime(true)*1000);$pass=0;
 foreach($dashboard['panels'] as $panel){
  $target=$panel['targets'][0]+['intervalMs'=>3600000,'maxDataPoints'=>1000];
  $result=grafana('/api/ds/query',['from'=>(string)($now-30*86400000),'to'=>(string)$now,'queries'=>[$target]])['results']['A'];
  $count=0;
  foreach($result['frames']??[] as $frame)$count+=count($frame['data']['values'][0]??[]);
  if(($result['error']??null)||$count===0)throw new RuntimeException($panel['title'].': '.json_encode($result,JSON_UNESCAPED_UNICODE));
  printf("PASS %s · %d строк\n",$panel['title'],$count);$pass++;
 }
 printf("Итого: %d PASS, 0 FAIL\n",$pass);
}catch(Throwable $e){fwrite(STDERR,$e->getMessage().PHP_EOL);exit(1);}
