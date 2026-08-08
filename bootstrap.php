<?php

declare(strict_types=1);

/**
 * Hexgate's dependency-free runtime loader.
 *
 * All required SFTP classes are bundled with the application. No package
 * manager, installer, generated loader, or command-line setup is required.
 */

$prefixes = [
    'Hexgate\\' => __DIR__ . '/src/',
    'phpseclib3\\' => __DIR__ . '/lib/phpseclib/',
    'ParagonIE\\ConstantTime\\' => __DIR__ . '/lib/constant-time/',
];

spl_autoload_register(static function (string $class) use ($prefixes): void {
    foreach ($prefixes as $prefix => $directory) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }

        $relative = substr($class, strlen($prefix));
        $file = $directory . str_replace('\\', '/', $relative) . '.php';

        if (is_file($file)) {
            require $file;
        }

        return;
    }
});

// phpseclib's bootstrap defines compatibility constants used by SFTP.
$phpseclibBootstrap = __DIR__ . '/lib/phpseclib/bootstrap.php';
if (is_file($phpseclibBootstrap)) {
    require_once $phpseclibBootstrap;
}
