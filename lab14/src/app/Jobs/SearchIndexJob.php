<?php
declare(strict_types=1);
final class SearchIndexJob
{
    public static function handle(array $payload): void
    {
        Search::locked(function()use($payload){
            if(isset($payload['event_id'])){
                $id=(int)$payload['event_id'];$docs=Search::documents(id:$id);
                if($docs)Search::indexDocument($docs[0]);else Search::deleteDocument($id);
                return;
            }
            $after=0;
            while($docs=Search::documents($after,venue:$payload['venue_id']??null,category:$payload['category_id']??null)){
                Search::bulk(Search::alias(),$docs);$after=end($docs)['id'];
            }
            Search::request('POST','/'.Search::alias().'/_refresh',null,30);
        });
    }
}
