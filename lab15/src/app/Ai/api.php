<?php
declare(strict_types=1);

function aiTextInput(string $key,int $max): string
{
    $input=body()[$key]??null;
    if(!is_string($input)||trim($input)===''||mb_strlen($input)>$max)fail('Некорректное поле '.$key,422);
    return trim($input);
}

function aiRoutes(string $path,string $method,array $actor): void
{
    $eventRoute=preg_match('#^/api/events/(\d+)/ai/(summary|classify)$#',$path,$eventMatch);
    $venueRoute=preg_match('#^/api/venues/(\d+)/ai/summary$#',$path,$venueMatch);
    $jobRoute=preg_match('#^/api/ai/jobs/(\d+)$#',$path,$jobMatch);
    if(!$eventRoute&&!$venueRoute&&!$jobRoute&&!in_array($path,['/api/ai/status','/api/ai/describe','/api/ai/ask'],true))return;
    $read=$jobRoute||$path==='/api/ai/status';
    if($method!==($read?'GET':'POST'))respond(['error'=>'Метод не поддерживается'],405,['Allow'=>$read?'GET':'POST']);
    $userId=(int)$actor['id'];
    try{
        if($path==='/api/ai/status'){
            $cfg=AiService::config();
            $name=$cfg['mode']==='anthropic'?'ANTHROPIC_API_KEY':'OPENAI_API_KEY';
            respond(['mode'=>$cfg['mode'],'model'=>$cfg['model'],'key_configured'=>$cfg['mode']!=='mock'&&trim(getenv($name)?:'')!=='']);
        }
        if($jobRoute){
            $job=row('ai_jobs',(int)$jobMatch[1]);
            if(!$job)fail('Задание не найдено',404);
            if((int)$job['user_id']!==$userId&&$actor['role']!=='manager')fail('Недостаточно прав',403);
            unset($job['user_id']);
            respond($job);
        }
        if($venueRoute){
            $venue=(int)$venueMatch[1];
            if(!row('venues',$venue))fail('Площадка не найдена',404);
            $pdo=db();$pdo->beginTransaction();
            $stmt=$pdo->prepare('INSERT INTO ai_jobs(user_id,venue_id) VALUES (:user,:venue) RETURNING id');
            $stmt->execute(['user'=>$userId,'venue'=>$venue]);$id=(int)$stmt->fetchColumn();
            $job=Jobs::make('ai_summary',['id'=>$id]);Jobs::stage($job);
            $pdo->commit();Jobs::afterCommit($job);
            respond(['id'=>$id,'status'=>'queued'],202,['Location'=>"/api/ai/jobs/$id"]);
        }
        $sources=[];$validate=null;
        if($eventRoute){
            $event=row('events',(int)$eventMatch[1]);
            if(!$event)fail('Мероприятие не найдено',404);
            $feature=$eventMatch[2];
            if($feature==='classify'){
                $prompt=AiFeatures::classifyPrompt($event);
                $validate=AiFeatures::parseClassification(...);
            }else{
                $variant=$_GET['variant']??'short';
                if(!in_array($variant,['short','detailed'],true))fail('Вариант резюме: short или detailed',422);
                $detailed=$variant==='detailed';
                $feature=$detailed?'summary_detailed':'summary';
                $prompt=AiFeatures::summaryPrompt($event,$detailed);
            }
        }elseif($path==='/api/ai/describe'){
            $feature='describe';$prompt=AiFeatures::describePrompt(aiTextInput('title',200));
        }else{
            $feature='ask';$question=aiTextInput('question',500);
            $retrieved=AiFeatures::retrieve($question);
            $prompt=AiFeatures::askPrompt($question,$retrieved);
            $sources=array_map(fn($event)=>['id'=>$event['id'],'title'=>$event['title']],$retrieved);
        }
        $result=AiService::ask($feature,$prompt,$userId,$validate);
        $data=['text'=>$result['text'],'sources'=>$sources];
        if(isset($result['validated']))$data+=$result['validated'];
        respond($data,200,['X-AI-Cache'=>$result['cache']]);
    }catch(AiException $error){
        $status=$error->getCode()===429?429:502;
        $headers=$status===429?['Retry-After'=>(string)($error->retryAfter??1)]:[];
        respond(['error'=>$error->getMessage()],$status,$headers);
    }
}
