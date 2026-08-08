<?php

declare(strict_types=1);

namespace Hexgate\Support;

/**
 * Extension tables. Drives download headers, the editor's syntax mode, and the
 * icon glyph a row gets in the list.
 */
final class Mime
{
    private const TYPES = [
        'txt' => 'text/plain', 'log' => 'text/plain', 'md' => 'text/markdown',
        'html' => 'text/html', 'htm' => 'text/html', 'xhtml' => 'application/xhtml+xml',
        'css' => 'text/css', 'scss' => 'text/x-scss', 'sass' => 'text/x-sass', 'less' => 'text/x-less',
        'js' => 'text/javascript', 'mjs' => 'text/javascript', 'cjs' => 'text/javascript',
        'jsx' => 'text/jsx', 'ts' => 'text/typescript', 'tsx' => 'text/tsx',
        'json' => 'application/json', 'jsonc' => 'application/json', 'map' => 'application/json',
        'xml' => 'application/xml', 'svg' => 'image/svg+xml', 'rss' => 'application/rss+xml',
        'yml' => 'text/yaml', 'yaml' => 'text/yaml', 'toml' => 'text/x-toml', 'ini' => 'text/plain',
        'php' => 'application/x-httpd-php', 'phtml' => 'application/x-httpd-php',
        'py' => 'text/x-python', 'rb' => 'text/x-ruby', 'pl' => 'text/x-perl',
        'go' => 'text/x-go', 'rs' => 'text/x-rustsrc', 'java' => 'text/x-java',
        'c' => 'text/x-csrc', 'h' => 'text/x-csrc', 'cpp' => 'text/x-c++src', 'hpp' => 'text/x-c++src',
        'cs' => 'text/x-csharp', 'swift' => 'text/x-swift', 'kt' => 'text/x-kotlin',
        'sh' => 'text/x-sh', 'bash' => 'text/x-sh', 'zsh' => 'text/x-sh', 'fish' => 'text/x-sh',
        'ps1' => 'application/x-powershell', 'bat' => 'text/plain', 'cmd' => 'text/plain',
        'sql' => 'text/x-sql', 'graphql' => 'application/graphql', 'gql' => 'application/graphql',
        'lua' => 'text/x-lua', 'r' => 'text/x-rsrc', 'dart' => 'application/dart',
        'vue' => 'text/x-vue', 'svelte' => 'text/html', 'twig' => 'text/html', 'blade' => 'text/html',
        'dockerfile' => 'text/x-dockerfile', 'diff' => 'text/x-diff', 'patch' => 'text/x-diff',
        'csv' => 'text/csv', 'tsv' => 'text/tab-separated-values',
        'pdf' => 'application/pdf',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'avif' => 'image/avif', 'bmp' => 'image/bmp', 'ico' => 'image/x-icon',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'flac' => 'audio/flac',
        'm4a' => 'audio/mp4', 'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska',
        'mov' => 'video/quicktime', 'avi' => 'video/x-msvideo',
        'zip' => 'application/zip', 'gz' => 'application/gzip', 'tgz' => 'application/gzip',
        'bz2' => 'application/x-bzip2', 'xz' => 'application/x-xz', 'tar' => 'application/x-tar',
        '7z' => 'application/x-7z-compressed', 'rar' => 'application/vnd.rar',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
        'exe' => 'application/vnd.microsoft.portable-executable', 'dll' => 'application/octet-stream',
        'so' => 'application/octet-stream', 'bin' => 'application/octet-stream',
        'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    /** Files without an extension that are still plain text. */
    private const BARE_TEXT = [
        'dockerfile', 'makefile', 'rakefile', 'gemfile', 'procfile', 'jenkinsfile',
        'license', 'licence', 'readme', 'changelog', 'authors', 'contributing', 'notice',
        'copying', 'install', 'todo', 'version', 'codeowners', 'vagrantfile', 'brewfile',
    ];

    /** Dotfiles that are text even though the "extension" is the whole name. */
    private const DOT_TEXT = [
        'gitignore', 'gitattributes', 'gitmodules', 'gitkeep', 'env', 'editorconfig',
        'htaccess', 'htpasswd', 'npmrc', 'nvmrc', 'yarnrc', 'babelrc', 'eslintrc',
        'prettierrc', 'stylelintrc', 'dockerignore', 'bashrc', 'bash_profile', 'zshrc',
        'profile', 'vimrc', 'inputrc', 'curlrc', 'wgetrc', 'netrc', 'gitconfig',
    ];

    public static function forPath(string $path): string
    {
        $ext = Path::extension($path);
        if ($ext !== '' && isset(self::TYPES[$ext])) {
            return self::TYPES[$ext];
        }

        $name = strtolower(Path::basename($path));
        if (in_array($name, self::BARE_TEXT, true)) {
            return 'text/plain';
        }
        if (str_starts_with($name, '.') && in_array(substr($name, 1), self::DOT_TEXT, true)) {
            return 'text/plain';
        }

        return 'application/octet-stream';
    }

    /** Best-guess: would opening this in the editor be useful? */
    public static function isEditable(string $path): bool
    {
        $type = self::forPath($path);

        if (str_starts_with($type, 'text/')) {
            return true;
        }

        return in_array($type, [
            'application/json', 'application/xml', 'application/graphql', 'application/dart',
            'application/x-httpd-php', 'application/x-powershell', 'application/rss+xml',
            'application/xhtml+xml', 'image/svg+xml',
        ], true);
    }

    public static function isImage(string $path): bool
    {
        $type = self::forPath($path);

        return str_starts_with($type, 'image/') && $type !== 'image/svg+xml';
    }

    public static function isMedia(string $path): bool
    {
        $type = self::forPath($path);

        return str_starts_with($type, 'audio/') || str_starts_with($type, 'video/');
    }

    /** A coarse bucket the UI colours and icons by. */
    public static function kind(string $path): string
    {
        $ext = Path::extension($path);
        $type = self::forPath($path);

        if (self::isImage($path) || $type === 'image/svg+xml') {
            return 'image';
        }
        if (str_starts_with($type, 'audio/')) {
            return 'audio';
        }
        if (str_starts_with($type, 'video/')) {
            return 'video';
        }
        if (in_array($ext, ['zip', 'gz', 'tgz', 'bz2', 'xz', 'tar', '7z', 'rar'], true)) {
            return 'archive';
        }
        if (in_array($ext, ['woff', 'woff2', 'ttf', 'otf'], true)) {
            return 'font';
        }
        if ($type === 'application/pdf') {
            return 'pdf';
        }
        if (in_array($ext, ['exe', 'dll', 'so', 'bin', 'dmg', 'deb', 'rpm', 'msi', 'app'], true)) {
            return 'binary';
        }
        if (in_array($ext, ['json', 'yml', 'yaml', 'toml', 'ini', 'xml', 'env', 'conf', 'cfg'], true)) {
            return 'config';
        }
        if (in_array($ext, ['md', 'txt', 'log', 'rst', 'csv', 'tsv'], true)) {
            return 'doc';
        }
        if (self::isEditable($path)) {
            return 'code';
        }

        return 'file';
    }
}
