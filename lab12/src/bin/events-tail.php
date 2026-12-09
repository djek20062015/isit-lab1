<?php
require dirname(__DIR__).'/app/bootstrap.php';
try {
    $input=['limit'=>'20'];
    foreach(array_slice($argv,1) as $arg){
        if(!str_starts_with($arg,'--')||!str_contains($arg,'='))throw new InvalidArgumentException('Формат --type=login');
        [$key,$value]=explode('=',substr($arg,2),2);
        $input[$key==='user'?'user_id':$key]=$value;
    }
    [$rows,$total]=EventRepository::search($input);
    echo "Всего: $total\n";
    foreach($rows as $row)echo json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);exit(1);}
