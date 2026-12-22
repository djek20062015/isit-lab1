<?php
declare(strict_types=1);
require __DIR__.'/http.php';
$root=dirname(__DIR__,2);
$folder=$root.'/docs';
foreach($argv as $arg)if(str_starts_with($arg,'--docs=')){$folder=substr($arg,7);$root=dirname($folder);}
$pass=$fail=0;
$files=[
    $root.'/README.md'=>['## Цель','## Запуск с чистого клона','## Проверки','## Оптимизация','## Демонстрация','## Чек-лист','## Заключение'],
    $folder.'/architecture.md'=>['## Компоненты','## Путь запроса','../images/architecture.png'],
    $folder.'/testing.md'=>['## Результаты','run-all.php'],
    $folder.'/changes.md'=>['## Замеры','## Планы PostgreSQL','profile-before.txt','profile-after.txt'],
    $folder.'/demo.md'=>['## План на 9 минут','## Запасной план','## Вопросы к защите'],
];
foreach($files as $path=>$markers){
    $content=is_file($path)?file_get_contents($path):'';
    $name=basename($path);
    check("$name существует",strlen($content)>100);
    check("$name заполнен",str_contains($content,'EventManager')&&!preg_match('/\bTODO\b|ЗАПОЛНИТЕ/u',$content));
    foreach($markers as $marker)check("$name — $marker",str_contains($content,$marker));
    if($name==='testing.md')check('Матрица включает не менее 12 сценариев',preg_match_all('/^\| \d+ \|/m',$content)>=12);
}
check('Изображение архитектуры',is_file($root.'/images/architecture.png'));
echo "Документация: $pass успешно, $fail ошибок\n";
exit((int)($fail>0));
