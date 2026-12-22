<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

if (!in_array('--stub', $argv, true)) {
    try {
        $config = AiService::config();
        $result = AiService::client($config)->complete('Ответь кратко.', 'Проверка соединения.', $config+['feature'=>'check']);
        printf("AI-сервис отвечает. Режим %s, модель %s, токены %d/%d\n",
            $config['mode'], $config['model'], $result['input_tokens'], $result['output_tokens']);
    } catch (Throwable $e) {fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1);}
    exit;
}
$directory = sys_get_temp_dir().'/eventmanager-ai-'.bin2hex(random_bytes(6));
mkdir($directory, 0700);
putenv('AI_STUB_STATE='.$directory);
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$flags = json_decode(getenv('LAB11_PHP_ARGS')?:'[]', true, 512, JSON_THROW_ON_ERROR);
$process = proc_open([PHP_BINARY,...$flags,'-S',$address,__DIR__.'/ai-stub.php'],
    [1=>['file',$directory.'/server.log','a'],2=>['file',$directory.'/server.log','a']], $pipes);
$make = fn(string $class,string $scenario) => new $class("http://$address/$scenario/v1",'test-fixture','stub-model');
$options = ['timeout'=>1,'retry_delay_us'=>1000];
$pass = $fail = 0;
$check = function(string $label,bool $ok) use (&$pass,&$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok?'PASS ':'FAIL ').$label.PHP_EOL;
};
try {
    for ($i=0; $i<40; $i++) {
        $probe = @stream_socket_client('tcp://'.$address, $number, $error, 0.1);
        if ($probe) {fclose($probe); break;}
        usleep(50000);
    }
    foreach ([AnthropicClient::class, OpenAiClient::class] as $class) {
        $result = $make($class,'ok')->complete('Instruction','Data',$options);
        $check("$class текст и токены", $result['text']===($class===AnthropicClient::class?"Ready\nSecond block":'Ready')
            && $result['input_tokens']===4 && $result['output_tokens']===2);
        foreach (['400'=>[400,false],'401'=>[401,false],'429'=>[429,true],'500'=>[500,true],
                     'malformed'=>[502,false],'missing'=>[502,false],'slow'=>[503,true]] as $scenario=>[$code,$retry]) {
            try {
                $make($class,(string)$scenario)->complete('Instruction','Data',$options);
                $check("$class $scenario",false);
            } catch (AiException $e) {
                $check("$class $scenario", $e->getCode()===$code && $e->retryable===$retry
                    && ($code!==429||$e->retryAfter===1) && !str_contains($e->getMessage(),'synthetic-private'));
            }
            if ($scenario==='slow') usleep(1100000);
        }
        $scenario='flaky-'.bin2hex(random_bytes(6));
        $response=AiService::callWithRetry($make($class,$scenario),'Instruction','Data',$options);
        $check("$class повтор до третьей попытки",str_starts_with($response['text'],'Ready')
            && file_get_contents($directory.'/'.$scenario)==='3');
    }
} finally {
    if (is_resource($process)) {proc_terminate($process); proc_close($process);}
    foreach (glob($directory.'/*') as $file) unlink($file);
    rmdir($directory);
}
echo "Итого: $pass успешно, $fail ошибок\n";
exit((int)($fail>0));
