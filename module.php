<?php

declare(strict_types=1);

/**
 * Serves the browser modules with a resolved cache-busting version.
 *
 * `app.js` imports `./api.js` and friends by relative path. A version on the
 * entry script alone leaves every imported module cached indefinitely, so an
 * updated file can sit on the server while the browser keeps running the old
 * copy. Each import carries a placeholder that this script replaces with one
 * stamp shared by the whole module graph.
 */

$directory = __DIR__ . '/assets/js/';
$name = (string) ($_GET['m'] ?? '');

// Only ever serve a plain filename from the module directory.
if (preg_match('/^[A-Za-z0-9_-]+\.js$/', $name) !== 1) {
    http_response_code(400);
    exit;
}

$file = $directory . $name;
if (!is_file($file)) {
    http_response_code(404);
    exit;
}

$newest = 0;
foreach ((array) glob($directory . '*.js') as $module) {
    $newest = max($newest, (int) @filemtime((string) $module));
}
$version = (string) ($newest ?: time());

$source = (string) file_get_contents($file);
$source = str_replace('__HEXGATE_V__', $version, $source);

$etag = '"' . md5($version . $name) . '"';

header('Content-Type: text/javascript; charset=utf-8');
header('Cache-Control: public, max-age=31536000, immutable');
header('ETag: ' . $etag);
header('X-Content-Type-Options: nosniff');

if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
    http_response_code(304);
    exit;
}

echo $source;
