<?php
declare(strict_types=1);

final class OpenAiClient implements AiClient
{
    public function __construct(private string $base,private string $key,private string $model){}
    public function complete(string $system,string $user,array $options): array
    {
        if($this->key===''&&parse_url($this->base,PHP_URL_HOST)==='api.openai.com'){
            throw new AiException('AI-сервис не настроен',401);
        }
        $headers=$this->key===''?[]:['Authorization: Bearer '.$this->key];
        return self::parse(...AiHttp::post($this->base.'/chat/completions',[
            'model'=>$this->model,'max_tokens'=>512,'temperature'=>0.1,
            'messages'=>[['role'=>'system','content'=>$system],['role'=>'user','content'=>$user]],
        ],$headers,$options['timeout']));
    }
    public static function parse(int $code,array $headers,string $raw): array
    {
        $body=AiHttp::decode($code,$headers,$raw);
        return AiHttp::result($body['choices'][0]['message']['content']??null,$body['usage']['prompt_tokens']??null,$body['usage']['completion_tokens']??null);
    }
}
