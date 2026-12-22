<?php
declare(strict_types=1);

final class AnthropicClient implements AiClient
{
    public function __construct(private string $base,private string $key,private string $model){}
    public function complete(string $system,string $user,array $options): array
    {
        if($this->key==='')throw new AiException('AI-сервис не настроен',401);
        return self::parse(...AiHttp::post($this->base.'/messages',[
            'model'=>$this->model,'system'=>$system,'max_tokens'=>512,'temperature'=>0.1,
            'messages'=>[['role'=>'user','content'=>$user]],
        ],['x-api-key: '.$this->key,'anthropic-version: 2023-06-01'],$options['timeout']));
    }
    public static function parse(int $code,array $headers,string $raw): array
    {
        $body=AiHttp::decode($code,$headers,$raw);
        $blocks=$body['content']??null;
        if(!is_array($blocks))throw AiHttp::formatError();
        $parts=[];
        foreach($blocks as $block){
            if(is_array($block)&&($block['type']??null)==='text'&&is_string($block['text']??null))$parts[]=$block['text'];
        }
        return AiHttp::result(implode("\n",$parts),$body['usage']['input_tokens']??null,$body['usage']['output_tokens']??null);
    }
}
