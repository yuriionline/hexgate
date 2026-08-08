<?php

declare(strict_types=1);

/**
 * The single JSON/stream endpoint. Everything the UI does arrives here as
 * ?action=<name>.
 */

require __DIR__ . '/bootstrap.php';

// Errors belong in the JSON envelope, not half-rendered into a response body.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

mb_internal_encoding('UTF-8');

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

(new Hexgate\Api())->handle();
