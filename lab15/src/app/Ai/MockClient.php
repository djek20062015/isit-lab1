<?php
declare(strict_types=1);
final class MockClient implements AiClient
{
    public function complete(string $system,string $user,array $options): array
    {
        if(str_contains($user,'[[mock:fail]]'))throw new AiException('AI-сервис временно недоступен',503);
        preg_match('/^Название: (.+)$/mu',$user,$match);
        $title=$match[1]??'выбранные мероприятия';
        preg_match('/^Описание: (.+)$/mu',$user,$description);
        $detail=isset($description[1])?' '.$description[1]:'';
        $text=match($options['feature']){
            'classify'=>str_contains($user,'[[mock:badjson]]')?'Ответ без JSON':'{"priority":"medium","tags":["мероприятие","организация"]}',
            'describe'=>"Для «{$title}» требуется согласовать дату, площадку и программу. После согласования подготовить материалы для участников.",
            'ask'=>str_contains($user,'ID: ')?'По найденным мероприятиям можно проверить описание и текущий статус в источниках.':'В EventManager не найдено подходящих мероприятий для ответа.',
            'venue_summary'=>"На площадке «{$title}» запланированы мероприятия, перечисленные в выборке. Для уточнения сверьте их статусы.",
            'summary_detailed'=>"«{$title}». Содержание:$detail Контроль: проверить статус, даты и площадку мероприятия.",
            default=>"«{$title}» — краткое резюме мероприятия.$detail",
        };
        return AiHttp::result($text,(int)ceil(mb_strlen($system.$user)/4),(int)ceil(mb_strlen($text)/4));
    }
}
