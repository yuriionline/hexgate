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
        $type = $_SERVER['CONTENT_TYPE'] ?? '';

        if (str_contains($type, 'application/json')) {
            $raw = file_get_contents('php://input') ?: '';
            $parsed = json_decode($raw, true);

            return is_array($parsed) ? $parsed : [];
        }

        return $_POST;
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
