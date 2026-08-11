<?php

declare(strict_types=1);

/**
 * Hexgate upload diagnostic.
 *
 * Uploads keep failing in a way that only your server can explain. This page
 * sends the same request Hexgate does, three different ways, and reports what
 * PHP actually received. It touches no connections and writes no files.
 *
 * Open it in a browser, press the button, and send back what it prints.
 * Delete this file when the problem is solved.
 */

// ---------------------------------------------------------------- endpoint

if (($_GET['probe'] ?? '') !== '') {
    header('Content-Type: application/json');

    $mode = (string) $_GET['probe'];
    $declared = (int) ($_GET['size'] ?? 0);

    $raw = file_get_contents('php://input');
    $rawLength = $raw === false ? -1 : strlen($raw);

    $files = [];
    foreach ($_FILES as $field => $info) {
        $files[$field] = [
            'name' => $info['name'] ?? null,
            'size' => $info['size'] ?? null,
            'error' => $info['error'] ?? null,
            'tmp_exists' => isset($info['tmp_name']) && is_file((string) $info['tmp_name']),
        ];
    }

    echo json_encode([
        'mode' => $mode,
        'declared_bytes' => $declared,
        'php_input_bytes' => $rawLength,
        'php_input_sha1' => $rawLength > 0 ? sha1((string) $raw) : null,
        'post_fields' => array_keys($_POST),
        'post_count' => count($_POST),
        'files' => $files,
        'content_length_header' => $_SERVER['CONTENT_LENGTH'] ?? null,
        'content_type_header' => $_SERVER['CONTENT_TYPE'] ?? null,
        'transfer_encoding' => $_SERVER['HTTP_TRANSFER_ENCODING'] ?? null,
        'content_encoding' => $_SERVER['HTTP_CONTENT_ENCODING'] ?? null,
        'payload_header_present' => isset($_SERVER['HTTP_X_HEXGATE_PAYLOAD']),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// ------------------------------------------------------------------- page

$ini = [
    'PHP version' => PHP_VERSION,
    'Server software' => $_SERVER['SERVER_SOFTWARE'] ?? '(unknown)',
    'post_max_size' => ini_get('post_max_size'),
    'upload_max_filesize' => ini_get('upload_max_filesize'),
    'enable_post_data_reading' => ini_get('enable_post_data_reading'),
    'file_uploads' => ini_get('file_uploads'),
    'upload_tmp_dir' => ini_get('upload_tmp_dir') ?: sys_get_temp_dir(),
    'max_input_time' => ini_get('max_input_time'),
    'memory_limit' => ini_get('memory_limit'),
    'SAPI' => PHP_SAPI,
];
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Hexgate upload diagnostic</title>
<style>
  body { font: 14px/1.6 ui-monospace, "SF Mono", Menlo, Consolas, monospace;
         max-width: 900px; margin: 40px auto; padding: 0 20px;
         background: #0d1112; color: #ccd8d6; }
  h1 { font-size: 18px; letter-spacing: .04em; text-transform: uppercase; }
  h2 { font-size: 14px; margin-top: 28px; color: #3fc7b4; }
  table { border-collapse: collapse; width: 100%; }
  td { padding: 3px 10px 3px 0; border-bottom: 1px solid #253032; vertical-align: top; }
  td:first-child { color: #8b9c9a; white-space: nowrap; }
  button { font: inherit; padding: 10px 18px; background: #3fc7b4; color: #0d1112;
           border: 0; border-radius: 3px; cursor: pointer; font-weight: 700; }
  pre { background: #11171a; border: 1px solid #253032; padding: 14px;
        overflow-x: auto; white-space: pre-wrap; word-break: break-word; }
  .ok { color: #7bd88f; } .bad { color: #f08bb4; }
</style>
</head>
<body>

<h1>Hexgate upload diagnostic</h1>

<p>This sends a small test file three ways and reports what PHP received.
Nothing is written and no server is contacted.</p>

<h2>Server</h2>
<table>
<?php foreach ($ini as $label => $value): ?>
  <tr><td><?= htmlspecialchars((string) $label) ?></td><td><?= htmlspecialchars((string) $value) ?></td></tr>
<?php endforeach; ?>
</table>

<h2>Test</h2>
<p><button id="run" type="button">Run the test</button></p>
<pre id="out">Press the button.</pre>

<script>
const OUT = document.getElementById('out');

// A known payload: 2048 bytes, every byte value, so truncation is obvious.
const bytes = new Uint8Array(2048);
for (let i = 0; i < bytes.length; i++) bytes[i] = i % 256;
const blob = new Blob([bytes], { type: 'application/octet-stream' });

async function sha1(buffer) {
  const digest = await crypto.subtle.digest('SHA-1', buffer);
  return [...new Uint8Array(digest)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

function send(url, body, headers) {
  return new Promise((resolve) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', url);
    for (const [k, v] of Object.entries(headers || {})) xhr.setRequestHeader(k, v);
    xhr.addEventListener('load', () => {
      try { resolve(JSON.parse(xhr.responseText)); }
      catch { resolve({ error: 'Not JSON. HTTP ' + xhr.status, body: xhr.responseText.slice(0, 400) }); }
    });
    xhr.addEventListener('error', () => resolve({ error: 'Request failed at the network level.' }));
    xhr.send(body);
  });
}

document.getElementById('run').addEventListener('click', async () => {
  OUT.textContent = 'Running…';
  const expected = await sha1(await blob.arrayBuffer());
  const lines = [];
  lines.push('Expected: 2048 bytes, sha1 ' + expected, '');

  // 1. multipart, exactly as a normal upload
  const form = new FormData();
  form.append('channel', 'test');
  form.append('path', '/');
  form.append('file', new File([blob], 'info.txt'), 'info.txt');
  const a = await send('?probe=multipart&size=2048', form);
  lines.push('1) multipart/form-data');
  lines.push(JSON.stringify(a, null, 1), '');

  // 2. raw body, what Hexgate now falls back to
  const b = await send('?probe=raw&size=2048&name=info.txt', blob,
    { 'Content-Type': 'application/octet-stream' });
  lines.push('2) raw body (application/octet-stream)');
  lines.push(JSON.stringify(b, null, 1), '');

  // 3. raw body declared as plain text, in case a filter targets binary
  const c = await send('?probe=rawtext&size=2048&name=info.txt', blob,
    { 'Content-Type': 'text/plain;charset=UTF-8' });
  lines.push('3) raw body (text/plain)');
  lines.push(JSON.stringify(c, null, 1), '');

  const verdict = [];
  const got = (r) => (r && typeof r.php_input_bytes === 'number' ? r.php_input_bytes : -1);
  if (a.files && a.files.file && a.files.file.size === 2048) verdict.push('multipart WORKS');
  else verdict.push('multipart BROKEN (file did not arrive intact)');
  verdict.push(got(b) === 2048 ? 'raw body WORKS' : 'raw body BROKEN (' + got(b) + ' of 2048 bytes)');
  verdict.push(got(c) === 2048 ? 'raw text WORKS' : 'raw text BROKEN (' + got(c) + ' of 2048 bytes)');

  lines.push('VERDICT');
  lines.push(verdict.join('\n'));
  OUT.textContent = lines.join('\n');
});
</script>

</body>
</html>
