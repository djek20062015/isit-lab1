<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/tests/http.php';

function stats(array $times): array
{
    sort($times,SORT_NUMERIC);
    return [array_sum($times)/count($times),$times[(int)ceil(.95*count($times))-1],max($times)];
}

$base=rtrim(getenv('APP_URL')?:'http://127.0.0.1:8000','/');
try {
    $login=callApi('POST','/api/auth/login',['email'=>'anna@example.com','password'=>'123456']);
    $token=$login['json']['token']??throw new RuntimeException('Вход профилировщика не выполнен');
    printf("Мероприятий: %d. Каждый сценарий: 2 прогрева, 15 измерений.\n",
        db()->query('SELECT count(*) FROM events')->fetchColumn());
    echo "| Сценарий | Среднее, мс | p95, мс | Макс., мс | SQL | Байт |\n|---|---:|---:|---:|---:|---:|\n";
    $scenarios=[
        'Кто я'=>'/api/auth/me',
        'ILIKE по редкому названию'=>'/api/search?q='.rawurlencode('№499983'),
        'Ближайшие мероприятия'=>'/api/events?sort=starts_at&limit=20',
        'Мероприятия площадки, первая страница'=>'/api/venues/1/events?limit=20',
    ];
    foreach ($scenarios as $label=>$path) {
        $times=[];
        for ($i=-2;$i<15;$i++) {
            $r=callApi('GET',$path,null,$token,null,['X-Cache-Mode: off','X-Search-Mode: postgres']);
            if ($r['status']!==200||!preg_match('/^X-Response-Time: ([\d.]+)/mi',$r['headers'],$match)
                ||!preg_match('/^X-DB-Queries: (\d+)/mi',$r['headers'],$queries)) {
                throw new RuntimeException("Нет корректного ответа профилирования для $label: {$r['status']}");
            }
            if ($i>=0) $times[]=(float)$match[1];
        }
        [$avg,$p95,$maximum]=stats($times);
        printf("| %s | %.3f | %.3f | %.3f | %d | %d |\n",$label,$avg,$p95,$maximum,$queries[1],strlen($r['body']));
    }
    if (in_array('--explain',$argv,true)) {
        $queries=[
            'редкое название'=>"SELECT id FROM events WHERE title ILIKE '%№499983%'",
            'расписание'=>'SELECT * FROM events ORDER BY starts_at,id DESC LIMIT 20',
            'первая страница площадки'=>'SELECT * FROM events WHERE venue_id=1 ORDER BY starts_at,id DESC LIMIT 20',
        ];
        foreach ($queries as $label=>$sql) {
            echo "\n$label\n";
            $plan=db()->query('EXPLAIN (ANALYZE, BUFFERS) '.$sql)->fetchAll(PDO::FETCH_COLUMN);
            echo implode("\n",$plan).PHP_EOL;
        }
    }
} catch (Throwable $e) {fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1);}
