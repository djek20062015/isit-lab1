<?php
declare(strict_types=1);
function responseHeader(array $response,string $name): ?string
{
    preg_match('/^'.preg_quote($name,'/').': *([^\r\n]+)/im',$response['headers'],$match);
    return $match[1]??null;
}
function phpCommand(string ...$arguments): array
{
    return [PHP_BINARY,...json_decode(getenv('LAB11_PHP_ARGS')?:'[]',true,512,JSON_THROW_ON_ERROR),...$arguments];
}
function runPhp(string $path,array $arguments=[],array $overrides=[]): int
{
    $process=proc_open(phpCommand($path,...$arguments),[1=>STDOUT,2=>STDERR],$pipes,
        dirname(__DIR__),array_replace(getenv(),$overrides));
    if (!is_resource($process)) throw new RuntimeException("Не запущен $path");
    return proc_close($process);
}
function startServer(array $overrides): array
{
    $socket=stream_socket_server('tcp://127.0.0.1:0');
    $address=stream_socket_get_name($socket,false);
    fclose($socket);
    $log=tempnam(sys_get_temp_dir(),'eventmanager-');
    $process=proc_open(phpCommand('-S',$address,'-t','public'),
        [1=>['file',$log,'a'],2=>['file',$log,'a']],$pipes,dirname(__DIR__),array_replace(getenv(),$overrides));
    for($i=0;$i<40;$i++){
        $probe=@stream_socket_client('tcp://'.$address,$code,$error,0.1);
        if($probe){fclose($probe);return [$process,'http://'.$address,$log];}
        usleep(50000);
    }
    stopServer([$process,'',$log]);
    throw new RuntimeException('Не запущен локальный экземпляр приложения');
}
function stopServer(array $server): void
{
    if(is_resource($server[0])){proc_terminate($server[0]);proc_close($server[0]);}
    unlink($server[2]);
}
