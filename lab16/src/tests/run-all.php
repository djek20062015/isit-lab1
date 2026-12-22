<?php
declare(strict_types=1);
require __DIR__.'/system-helpers.php';
$base=getenv('APP_URL')?:'http://127.0.0.1:8000';
$flags=array_slice($argv,1);
$env=[];
if(in_array('--skip-search',$flags,true))$env['SEARCH_ENABLED']='0';
if(in_array('--skip-analytics',$flags,true))$env['CLICKHOUSE_ENABLED']='0';
$suites=['cache-tests.php'=>[$base],'queue-tests.php'=>[$base],'audit-tests.php'=>[$base],
    'api-tests.php'=>[],'e2e-tests.php'=>$flags];
if(!isset($env['SEARCH_ENABLED']))$suites['search-tests.php']=[$base];
if(!isset($env['CLICKHOUSE_ENABLED'])){
    $suites['analytics-tests.php']=[$base];
    $suites['analytics-parity.php']=[];
    $suites['grafana-tests.php']=[];
}
$failed=0;
foreach($suites as $suite=>$options){
    echo "\n=== $suite ===\n";
    if(runPhp('bin/reset-db.php',[],$env)!==0){$failed++;continue;}
    if(in_array($suite,['analytics-parity.php','grafana-tests.php'],true)){
        if(runPhp('bin/seed-events.php',[],$env)!==0
            ||runPhp('bin/seed-search-events.php',[],$env)!==0
            ||runPhp('bin/export-events.php',['--all'],$env)!==0){$failed++;continue;}
    }
    if(runPhp("tests/$suite",$options,$env)!==0)$failed++;
}
foreach(['bin/ai-check.php'=>['--stub'],'tests/docs-check.php'=>[]] as $path=>$arguments){
    if(runPhp($path,$arguments,$env)!==0)$failed++;
}
printf("\nНаборов: %d. Не прошли: %d.\n",count($suites)+2,$failed);
exit((int)($failed>0));
