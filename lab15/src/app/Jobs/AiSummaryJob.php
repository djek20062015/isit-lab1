<?php
declare(strict_types=1);

final class AiSummaryJob
{
    public static function handle(int $id): void
    {
        $statement=db()->prepare("UPDATE ai_jobs SET status='processing' WHERE id=:id AND status IN ('queued','processing') RETURNING venue_id,user_id");
        $statement->execute(['id'=>$id]);
        $job=$statement->fetch();
        if(!$job)return;
        try{
            $venue=$job['venue_id']===null?null:row('venues',(int)$job['venue_id']);
            if(!$venue)throw new AiException('Площадка удалена',404);
            $statement=db()->prepare('SELECT id,title,status,description FROM events WHERE venue_id=:venue ORDER BY id DESC LIMIT 20');
            $statement->execute(['venue'=>$job['venue_id']]);
            $result=AiService::ask('venue_summary',AiFeatures::venuePrompt($venue,$statement->fetchAll()),(int)$job['user_id']);
            db()->prepare("UPDATE ai_jobs SET status='done',result=:result,error=NULL WHERE id=:id")->execute(['result'=>$result['text'],'id'=>$id]);
        }catch(AiException $error){
            db()->prepare("UPDATE ai_jobs SET status='failed',error=:error WHERE id=:id")->execute(['error'=>$error->getMessage(),'id'=>$id]);
        }
    }
}
