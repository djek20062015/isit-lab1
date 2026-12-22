<?php
declare(strict_types=1);

final class AiService
{
    public static function config(): array
    {
        $mode=getenv('AI_MODE')?:'mock';
        $model=match($mode){
            'anthropic'=>getenv('ANTHROPIC_MODEL')?:'claude-haiku-4-5',
            'openai'=>getenv('OPENAI_MODEL')?:'gpt-4.1-mini',
            'mock'=>'eventmanager-mock',
            default=>throw new AiException('Неизвестный режим AI',502),
        };
        return ['mode'=>$mode,'model'=>$model,
            'timeout'=>max(1,min(60,(int)(getenv('AI_TIMEOUT')?:20))),
            'max_attempts'=>max(1,min(3,(int)(getenv('AI_MAX_ATTEMPTS')?:3)))];
    }
    public static function client(array $config): AiClient
    {
        return match($config['mode']){
            'anthropic'=>new AnthropicClient(rtrim(getenv('ANTHROPIC_BASE_URL')?:'https://api.anthropic.com/v1','/'),trim(getenv('ANTHROPIC_API_KEY')?:''),$config['model']),
            'openai'=>new OpenAiClient(rtrim(getenv('OPENAI_BASE_URL')?:'https://api.openai.com/v1','/'),trim(getenv('OPENAI_API_KEY')?:''),$config['model']),
            'mock'=>new MockClient(),
        };
    }
    public static function callWithRetry(AiClient $client,string $system,string $user,array $options): array
    {
        $base=$options['retry_delay_us']??500000;
        $attempts=max(1,min(3,(int)($options['max_attempts']??3)));
        for($attempt=0;;$attempt++){
            try{return $client->complete($system,$user,$options);}
            catch(AiException $error){
                if(!$error->retryable||$attempt+1>=$attempts||($error->retryAfter??0)>10)throw $error;
                usleep(max($base*(2**$attempt),($error->retryAfter??0)*1000000));
            }
        }
    }
    public static function ask(string $feature,array $prompt,int $userId,?callable $validate=null): array
    {
        $start=hrtime(true);
        [$system,$user]=array_map(AiGuard::redact(...),$prompt);
        $cfg=self::config();
        $status='error';$cache='BYPASS';$result=[];
        try{
            try{$redis=(new Queue('ai'))->redis();}catch(Throwable){$redis=null;}
            $prefix=(getenv('REDIS_PREFIX')?:'eventapp16:cache:').'ai:';
            $baseUrl=$cfg['mode']==='openai'?(getenv('OPENAI_BASE_URL')?:'https://api.openai.com/v1'):(getenv('ANTHROPIC_BASE_URL')?:'https://api.anthropic.com/v1');
            $key=$prefix.'response:'.hash('sha256',json_encode([$cfg['mode'],$cfg['model'],$baseUrl,$feature,$system,$user],JSON_THROW_ON_ERROR));
            $enabled=$redis!==null&&!(getenv('APP_DEBUG')==='1'&&($_SERVER['HTTP_X_CACHE_MODE']??'')==='off');
            if($enabled){
                try{$raw=$redis->get($key);}catch(RedisException){$raw=false;$redis=null;$enabled=false;}
                $cached=is_string($raw)?json_decode($raw,true):null;
                if(is_array($cached)&&is_string($cached['text']??null)){
                    $result=$cached;$status='cached';$cache='HIT';
                    return $result+['cache'=>$cache];
                }
                $cache=$enabled?'MISS':'BYPASS';
            }
            if($redis===null&&$cfg['mode']!=='mock')throw new AiException('AI временно недоступен: лимит не может быть проверен',503);
            if($redis!==null)self::checkLimit($redis,$prefix,$userId);
            $result=self::callWithRetry(self::client($cfg),$system,$user,$cfg+['feature'=>$feature]);
            $result['text']=AiGuard::redact($result['text']);
            if($validate!==null)$result['validated']=$validate($result['text']);
            if($enabled){
                try{$redis->setex($key,900,json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));}
                catch(RedisException){$cache='BYPASS';}
            }
            $status='ok';
            return $result+['cache'=>$cache];
        }catch(AiException $error){
            if($error->getCode()===429)$status='limited';
            throw $error;
        }finally{
            Events::log('ai_request','Вызов AI',['user_id'=>$userId,'details'=>[
                'function'=>$feature,'model'=>$cfg['model'],'chars'=>mb_strlen($system.$user),
                'took_ms'=>round((hrtime(true)-$start)/1e6,2),'status'=>$status,
                'input_tokens'=>$result['input_tokens']??0,'output_tokens'=>$result['output_tokens']??0,
            ]]);
        }
    }
    private static function checkLimit(Redis $redis,string $prefix,int $userId): void
    {
        $debug=getenv('APP_DEBUG')==='1'?(int)($_SERVER['HTTP_X_AI_LIMIT']??0):0;
        $limit=$debug>0?min(100,$debug):max(1,(int)(getenv('AI_LIMIT')?:20));
        $now=time();$ttl=60-$now%60;
        $key=$prefix.'limit:'.$userId.':'.intdiv($now,60);
        $script="local n=redis.call('INCR',KEYS[1]); if n==1 then redis.call('EXPIRE',KEYS[1],ARGV[1]); end; return n";
        try{$count=$redis->eval($script,[$key,$ttl],1);}
        catch(RedisException){throw new AiException('Лимит AI временно недоступен',503);}
        if($count===false)throw new AiException('Лимит AI временно недоступен',503);
        if($count>$limit)throw new AiException('Лимит AI-запросов исчерпан',429,false,$ttl);
    }
}
