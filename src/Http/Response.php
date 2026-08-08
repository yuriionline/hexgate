<?php

declare(strict_types=1);

namespace Hexgate\Http;

final class Response
{
    /** @param array<string,mixed> $payload */
    public static function json(array $payload, int $status = 200): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
        }

        echo json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        exit;
    }

    public static function ok(array $payload = []): never
    {
        self::json(['ok' => true] + $payload);
    }

    public static function fail(string $message, ?string $hint = null, int $status = 400): never
    {
        self::json(['ok' => false, 'error' => $message, 'hint' => $hint], $status);
    }
}
