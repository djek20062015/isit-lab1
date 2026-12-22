<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/bootstrap.php';

try {
    $pdo=db();
    $pdo->beginTransaction();
    $pdo->query('SELECT pg_advisory_xact_lock(160016)');
    $expected=['organizers','venues','categories','tags','events','event_details','event_tags','registrations',
        'users','auth_tokens','cache_revisions','notifications','report_requests','job_outbox','audit_events','analytics_outbox','ai_jobs'];
    $existing=$pdo->query("SELECT tablename FROM pg_catalog.pg_tables WHERE schemaname='public'")->fetchAll(PDO::FETCH_COLUMN);
    $present=array_intersect($expected,$existing);
    if (count($present)===count($expected)) {
        $pdo->commit();
        echo "База уже создана. Данные сохранены.\n";
        exit;
    }
    if ($present) throw new RuntimeException('Обнаружена неполная схема EventManager. Проверьте подключение и выполните миграцию.');
    foreach (['schema.sql','seed.sql','optimization.sql'] as $file) {
        $pdo->exec(file_get_contents(dirname(__DIR__).'/sql/'.$file));
    }
    $pdo->commit();
    echo "Создана схема EventManager с начальными данными.\n";
} catch (Throwable $e) {
    if (isset($pdo)&&$pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR,"Инициализация не выполнена: ".$e->getMessage().PHP_EOL);
    exit(1);
}
