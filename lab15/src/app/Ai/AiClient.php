<?php
declare(strict_types=1);

interface AiClient
{
    /** @return array{text:string,input_tokens:int,output_tokens:int} */
    public function complete(string $system, string $user, array $options): array;
}
