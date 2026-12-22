<?php
declare(strict_types=1);

final class AiException extends RuntimeException
{
    public function __construct(string $message, int $code, public readonly bool $retryable=false, public readonly ?int $retryAfter=null)
    {
        parent::__construct($message,$code);
    }
}

final class AiHttp
{
    public static function post(string $url, array $payload, array $headers, int $timeout): array
    {
        $curl=curl_init($url);
        $responseHeaders=[];
        curl_setopt_array($curl,[
            CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_CONNECTTIMEOUT=>min(3,$timeout), CURLOPT_TIMEOUT=>$timeout,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER=>array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
            CURLOPT_HEADERFUNCTION=>static function($curl,string $line) use (&$responseHeaders):int {
                if(str_contains($line,':')){
                    [$name,$value]=explode(':',$line,2);
                    $responseHeaders[strtolower(trim($name))]=trim($value);
                }
                return strlen($line);
            },
        ]);
        $raw=curl_exec($curl);
        $code=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if($raw===false)throw new AiException('AI-сервис недоступен или не ответил вовремя',503,true);
        return [$code,$responseHeaders,$raw];
    }

    public static function decode(int $code,array $headers,string $raw): array
    {
        if($code<200||$code>=300){
            $value=$headers['retry-after']??null;
            $after=$value===null?null:(ctype_digit($value)?(int)$value:max(0,(strtotime($value)?:time())-time()));
            $message=match($code){
                401,403=>'AI-сервис отклонил учётные данные',
                429=>'AI-сервис временно ограничил запросы',
                default=>'Ошибка ответа AI-сервиса',
            };
            throw new AiException($message,$code,$code===429||$code>=500,$after);
        }
        $decoded=json_decode($raw,true);
        if(!is_array($decoded))throw self::formatError();
        return $decoded;
    }

    public static function result(mixed $text,mixed $input,mixed $output): array
    {
        if(!is_string($text)||trim($text)===''||!is_int($input)||!is_int($output)||$input<0||$output<0)throw self::formatError();
        return ['text'=>trim($text),'input_tokens'=>$input,'output_tokens'=>$output];
    }

    public static function formatError(): AiException
    {
        return new AiException('AI-сервис вернул неожиданный формат',502);
    }
}
