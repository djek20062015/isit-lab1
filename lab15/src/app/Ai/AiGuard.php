<?php
declare(strict_types=1);

final class AiGuard
{
    public static function redact(string $text): string
    {
        foreach(['OPENAI_API_KEY','ANTHROPIC_API_KEY'] as $name){
            $key=trim(getenv($name)?:'');
            if($key!=='')$text=str_replace($key,'[key]',$text);
        }
        return preg_replace([
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu',
            '/\bBearer\s+[A-Za-z0-9._~+\/=\-]+/i',
            '/\bsk-[a-zA-Z0-9_\-]{8,}/',
            '/\b[0-9a-f]{24,}\b/i',
            '/(?<!\w)(?:\+\d|[78])(?:[ ()-]*\d){10}(?!\w)/u',
            '/\b(?:password|passwd|пароль|api[_ -]?key|token)\s*[:=]\s*[^\s,;]+/iu',
        ],['[email]','[token]','[key]','[hex]','[phone]','[secret]'],$text)??'';
    }
    public static function safe(string $text,int $limit=1500): string
    {
        return mb_substr(str_replace('<','‹',self::redact($text)),0,$limit);
    }
}
