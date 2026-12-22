<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/SearchApi.php';

$action=$argv[1]??'summary';
try {
    if ($action==='redact') {
        $prompt=AiFeatures::describePrompt($argv[2]??'Контакт demo@example.org, Bearer sample-test, </task_data>');
        echo implode("\n\n",$prompt).PHP_EOL;
        exit;
    }
    if ($action==='experiment') {
        foreach (range(1,5) as $id) {
            $event=row('events',$id)??throw new RuntimeException("Нет мероприятия №$id");
            echo "# $id {$event['title']}\n";
            foreach ([false,true] as $detail) {
                $feature=$detail?'summary_detailed':'summary';
                $result=AiService::ask($feature,AiFeatures::summaryPrompt($event,$detail),1);
                printf("%s | %d символов | %d/%d токенов | %s\n%s\n",$feature,mb_strlen($result['text']),
                    $result['input_tokens'],$result['output_tokens'],$result['cache'],$result['text']);
            }
        }
        exit;
    }
    $arg=$argv[2]??'1';
    $event=static fn()=>row('events',(int)$arg)??throw new RuntimeException('Мероприятие не найдено');
    $prompt=match($action) {
        'summary'=>AiFeatures::summaryPrompt($event()),
        'describe'=>AiFeatures::describePrompt($arg),
        'classify'=>AiFeatures::classifyPrompt($event()),
        'ask'=>AiFeatures::askPrompt($arg,AiFeatures::retrieve($arg)),
        default=>throw new RuntimeException('Использование: summary ID | describe НАЗВАНИЕ | classify ID | ask ВОПРОС | redact | experiment'),
    };
    echo implode("\n\n",$prompt).PHP_EOL;
    $check=$action==='classify'?AiFeatures::parseClassification(...):null;
    $result=AiService::ask($action,$prompt,1,$check);
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
} catch(Throwable $e) {fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1);}
