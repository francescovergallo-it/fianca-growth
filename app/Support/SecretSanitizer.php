<?php

namespace App\Support;

class SecretSanitizer
{
    public static function sanitize(?string $value): string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }

        $patterns = [
            '/(key=)([^&\s]+)/i' => '$1[REDACTED]',
            '/(api[_-]?key["\':=\s]+)([A-Za-z0-9\-_]+)/i' => '$1[REDACTED]',
            '/(client_secret["\':=\s]+)([A-Za-z0-9\-_]+)/i' => '$1[REDACTED]',
            '/(access_token["\':=\s]+)([A-Za-z0-9\-_]+)/i' => '$1[REDACTED]',
            '/(refresh_token["\':=\s]+)([A-Za-z0-9\-_]+)/i' => '$1[REDACTED]',
            '/Bearer\s+[A-Za-z0-9\-\._~\+\/]+=*/i' => 'Bearer [REDACTED]',
            '/eyJ[A-Za-z0-9_\-]+?\.[A-Za-z0-9_\-]+?\.[A-Za-z0-9_\-]+/' => '[REDACTED_JWT]',
            '/-----BEGIN [A-Z ]+-----.*?-----END [A-Z ]+-----/s' => '[REDACTED_PEM]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }

        return $text;
    }
}

