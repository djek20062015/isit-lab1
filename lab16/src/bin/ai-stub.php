<?php
declare(strict_types=1);

$path = explode('/', trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/'));
[$scenario, $version] = array_pad($path, 2, '');
$claude = end($path) === 'messages';
header('Content-Type: application/json');
if ($scenario === 'health') {echo '{}'; return;}
if ($scenario === 'slow') sleep(2);
if (str_starts_with($scenario, 'flaky-') && preg_match('/^flaky-[a-f0-9]+$/', $scenario)) {
    $file = getenv('AI_STUB_STATE').'/'.$scenario;
    $attempt = is_file($file) ? (int)file_get_contents($file) : 0;
    file_put_contents($file, (string)($attempt + 1), LOCK_EX);
    if ($attempt < 2) {http_response_code(500); echo '{}'; return;}
}
if (in_array($scenario, ['400', '401', '429', '500'], true)) {
    http_response_code((int)$scenario);
    if ($scenario === '429') header('Retry-After: 1');
    echo '{"error":{"message":"synthetic-private-diagnostic"}}';
    return;
}
if ($scenario === 'malformed') {echo 'не JSON'; return;}
if ($scenario === 'missing') {echo '{}'; return;}
$body = json_decode(file_get_contents('php://input'), true);
$messages = $body['messages'] ?? [];
$valid = $version === 'v1' && $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($body['model'] ?? '') === 'stub-model'
    && ($claude
        ? ($body['system'] ?? '') === 'Instruction' && ($messages[0]['content'] ?? '') === 'Data'
            && isset($_SERVER['HTTP_X_API_KEY'], $_SERVER['HTTP_ANTHROPIC_VERSION'])
        : ($messages[0]['content'] ?? '') === 'Instruction' && ($messages[1]['content'] ?? '') === 'Data'
            && isset($_SERVER['HTTP_AUTHORIZATION']));
if (!$valid) {http_response_code(400); echo '{}'; return;}
echo json_encode($claude
    ? ['content'=>[['type'=>'text','text'=>'Ready'],['type'=>'text','text'=>'Second block']],
        'usage'=>['input_tokens'=>4,'output_tokens'=>2]]
    : ['choices'=>[['message'=>['content'=>'Ready']]],
        'usage'=>['prompt_tokens'=>4,'completion_tokens'=>2]], JSON_THROW_ON_ERROR);
