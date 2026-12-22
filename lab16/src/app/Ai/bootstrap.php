<?php
foreach(['AiClient','AiHttp','AnthropicClient','OpenAiClient','AiGuard','MockClient','AiFeatures','AiService'] as $name)require_once __DIR__."/$name.php";
