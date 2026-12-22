<?php
require dirname(__DIR__).'/app/bootstrap.php';
Events::log('login','Проверка журнала',['details'=>['email'=>'demo@example.com','Password'=>'hidden','nested'=>['access_token'=>'hidden','safe'=>42]]]);
$stmt=db()->prepare('SELECT details FROM audit_events WHERE request_id=:id');
$stmt->execute(['id'=>Events::requestId()]);
$raw=$stmt->fetchColumn();
if(!$raw || json_decode($raw,true)!==['email'=>'demo@example.com','nested'=>['safe'=>42]]){
    // JSONB does not preserve object key ordering.
    $data=json_decode($raw?:'{}',true);
    if(($data['email']??null)!=='demo@example.com'||($data['nested']??null)!==['safe'=>42]||count($data)!==2)exit(1);
}
echo "X-Request-Id: ".Events::requestId().PHP_EOL;
echo $raw.PHP_EOL."Журнал работает\n";
