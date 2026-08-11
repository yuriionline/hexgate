<?php

declare(strict_types=1);

namespace Hexgate\Http;

final class Request
{
    /** @var array<string,mixed> */
    private array $body;

    public function __construct()
    {
        $this->body = $this->readBody();
    }

    /** @return array<string,mixed> */
    private function readBody(): array
    {
        $type = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
        $body = [];

        // A raw upload carries file bytes, not fields. Reading php://input here
        // would consume the body before the upload handler ever sees it. A
        // header-carried upload has no body worth parsing either.
        if (($_GET['raw'] ?? '') === '1' || ($_GET['hdr'] ?? '') === '1') {
            return $_GET;
        }

        if (str_contains($type, 'application/json')) {
            $raw = file_get_contents('php://input') ?: '';
            $parsed = json_decode($raw, true);
            $body = is_array($parsed) ? $parsed : [];
        } else {
            $body = $_POST;

            // Hosts that strip php://input still deliver $_POST; hosts that
            // mangle individual fields still deliver the JSON envelope. Prefer
            // real fields and fall back to the envelope for anything missing.
            if (isset($body['__payload']) && is_string($body['__payload'])) {
                $envelope = json_decode($body['__payload'], true);
                unset($body['__payload']);
                if (is_array($envelope)) {
                    foreach ($envelope as $key => $value) {
                        if (!array_key_exists($key, $body) || $body[$key] === '') {
                            $body[$key] = $value;
                        }
                    }
                }
            }
        }

        // Last resort: a body-stripping proxy leaves $_POST empty as well.
        if ($body === []) {
            $raw = file_get_contents('php://input') ?: '';
            if ($raw !== '') {
                $parsed = json_decode($raw, true);
                if (is_array($parsed)) {
                    $body = $parsed;
                } else {
                    parse_str($raw, $form);
                    $body = $form;
                }
            }
        }

        // Some shared-host WAFs discard POST bodies for outbound-connection
        // forms. The browser repeats that small descriptor in a URL-safe base64
        // header, keeping credentials out of query strings and access logs.
        $encoded = $_SERVER['HTTP_X_HEXGATE_PAYLOAD'] ?? '';
        if (is_string($encoded) && $encoded !== '') {
            $encoded = strtr($encoded, '-_', '+/');
            $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
            $decoded = base64_decode($encoded, true);
            $payload = is_string($decoded) ? json_decode($decoded, true) : null;
            if (is_array($payload)) {
                foreach ($payload as $key => $value) {
                    if (!array_key_exists($key, $body) || $body[$key] === '') {
                        $body[$key] = $value;
                    }
                }
            }
        }

        return is_array($body) ? $body : [];
    }

    public function method(): string
    {
        return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    }

    public function action(): string
    {
        $action = $_GET['action'] ?? $this->body['action'] ?? '';

        return is_string($action) ? $action : '';
    }

    public function str(string $key, string $default = ''): string
    {
        $value = $this->body[$key] ?? $_GET[$key] ?? $default;

        return is_scalar($value) ? (string) $value : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->body[$key] ?? $_GET[$key] ?? $default;

        return is_numeric($value) ? (int) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->body[$key] ?? $_GET[$key] ?? null;

        if ($value === null) {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    /** @return list<mixed> */
    public function arr(string $key): array
    {
        $value = $this->body[$key] ?? $_GET[$key] ?? [];

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        return is_array($value) ? array_values($value) : [];
    }

    /** @return array<string,mixed> */
    public function map(string $key): array
    {
        $value = $this->body[$key] ?? [];

        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        return is_array($value) ? $value : [];
    }

    public function csrf(): ?string
    {
        $header = $_SERVER['HTTP_X_HEXGATE_CSRF'] ?? null;
        if (is_string($header) && $header !== '') {
            return $header;
        }
        $field = $this->body['csrf'] ?? $_GET['csrf'] ?? null;

        return is_string($field) ? $field : null;
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->body;
    }
}
