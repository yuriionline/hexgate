<?php

/**
 * Hexgate configuration.
 *
 * Copy this file to `config.php` and edit. Every key is optional; anything you
 * leave out falls back to the default in src/Config.php.
 */

return [
    /*
     * The "This server" pane browses the machine Hexgate runs on. Point this at
     * a directory to jail it there. Leaving it null exposes the entire host
     * filesystem to anyone who can open the page — only do that on localhost.
     */
    'host_root' => null,          // e.g. '/var/www' or 'C:/laragon/www'

    'host_start' => '/',          // opening directory, relative to host_root
    'host_enabled' => true,       // set false to hide the host pane completely

    /*
     * A shared password asked for before anything else is shown. Store a
     * password_hash() digest in production:
     *   php -r "echo password_hash('secret', PASSWORD_DEFAULT);"
     */
    'gate_password' => null,

    'max_edit_bytes' => 4 * 1024 * 1024,
    'max_upload_bytes' => 2 * 1024 * 1024 * 1024,
    'timeout' => 20,
    'session_lifetime' => 7200,

    'protocols' => ['sftp', 'ftp', 'ftps', 'webdav'],
];
