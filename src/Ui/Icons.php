<?php

declare(strict_types=1);

namespace Hexgate\Ui;

/**
 * One drawn icon set, 24x24 grid, 1.7 stroke, round caps and joins. No emoji,
 * no glyph substitutions. The same paths are mirrored in assets/js/icons.js so
 * client-rendered rows draw from the identical geometry.
 */
final class Icons
{
    private const PATHS = [
        // The mark: a hexagonal gate with a beam passing through it.
        'hexgate' => '<path d="M12 2.6 20.4 7v10L12 21.4 3.6 17V7z" stroke-width="1.6"/>'
            . '<path d="M8.4 12h7.2" stroke-width="1.8"/>'
            . '<path d="m12.8 9.2 2.8 2.8-2.8 2.8" stroke-width="1.8"/>',

        'folder' => '<path d="M3 7.5A1.5 1.5 0 0 1 4.5 6h3.9a1.5 1.5 0 0 1 1.2.6l1 1.4h8.9A1.5 1.5 0 0 1 21 9.5v8A1.5 1.5 0 0 1 19.5 19h-15A1.5 1.5 0 0 1 3 17.5z"/>',
        'folder-plus' => '<path d="M3 7.5A1.5 1.5 0 0 1 4.5 6h3.9a1.5 1.5 0 0 1 1.2.6l1 1.4h8.9A1.5 1.5 0 0 1 21 9.5v8A1.5 1.5 0 0 1 19.5 19h-15A1.5 1.5 0 0 1 3 17.5z"/><path d="M12 11v5M9.5 13.5h5"/>',
        'folder-up' => '<path d="M3 7.5A1.5 1.5 0 0 1 4.5 6h3.9a1.5 1.5 0 0 1 1.2.6l1 1.4h8.9A1.5 1.5 0 0 1 21 9.5v8A1.5 1.5 0 0 1 19.5 19h-15A1.5 1.5 0 0 1 3 17.5z"/><path d="M12 16v-4.6M9.9 13.2 12 11l2.1 2.2"/>',

        'file' => '<path d="M13.5 3H7a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 7 21h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M13.5 3v4.2a.8.8 0 0 0 .8.8h4.2"/>',
        'file-code' => '<path d="M13.5 3H7a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 7 21h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M13.5 3v4.2a.8.8 0 0 0 .8.8h4.2"/><path d="m10.6 12.8-1.6 1.7 1.6 1.7M13.4 12.8l1.6 1.7-1.6 1.7"/>',
        'file-text' => '<path d="M13.5 3H7a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 7 21h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M13.5 3v4.2a.8.8 0 0 0 .8.8h4.2"/><path d="M8.8 12.5h6.4M8.8 15.5h4.4"/>',
        'file-image' => '<path d="M13.5 3H7a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 7 21h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M13.5 3v4.2a.8.8 0 0 0 .8.8h4.2"/><circle cx="10" cy="13" r="1.1"/><path d="m8.6 17.4 2.5-2.6 1.6 1.6 1.4-1.4 1.4 1.5"/>',
        'file-archive' => '<path d="M13.5 3H7a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 7 21h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M13.5 3v4.2a.8.8 0 0 0 .8.8h4.2"/><path d="M10.6 4v2M12.4 6v2M10.6 8v2M12.4 10v2"/><rect x="10.4" y="13.2" width="2.6" height="3.4" rx=".8"/>',
        'file-media' => '<path d="M13.5 3H7a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 7 21h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M13.5 3v4.2a.8.8 0 0 0 .8.8h4.2"/><path d="m10.4 12.6 4 2.4-4 2.4z"/>',
        'file-config' => '<path d="M13.5 3H7a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 7 21h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M13.5 3v4.2a.8.8 0 0 0 .8.8h4.2"/><circle cx="12" cy="14.8" r="1.6"/><path d="M12 11.6v1M12 17v1M9.7 12.9l.8.6M13.5 16.1l.8.6M9.7 16.7l.8-.6M13.5 13.5l.8-.6"/>',
        'file-binary' => '<path d="M13.5 3H7a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 7 21h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M13.5 3v4.2a.8.8 0 0 0 .8.8h4.2"/><path d="M9 12.4h1.6v4.4H9zM13.4 12.4H15v4.4h-1.6z"/>',
        'file-font' => '<path d="M13.5 3H7a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 7 21h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M13.5 3v4.2a.8.8 0 0 0 .8.8h4.2"/><path d="M9.2 17.2 12 11.6l2.8 5.6M10.2 15.4h3.6"/>',
        'file-pdf' => '<path d="M13.5 3H7a1.5 1.5 0 0 0-1.5 1.5v15A1.5 1.5 0 0 0 7 21h10a1.5 1.5 0 0 0 1.5-1.5V8z"/><path d="M13.5 3v4.2a.8.8 0 0 0 .8.8h4.2"/><path d="M8.6 17.6c2-.6 3.4-2.6 4-4.4.4-1.2 0-2-.7-1.9-.8.1-.8 1.3-.3 2.7.7 1.9 2 3.2 3.6 3.4"/>',
        'link' => '<path d="M10.6 13.4a3.4 3.4 0 0 0 5 .3l2.2-2.2a3.4 3.4 0 0 0-4.8-4.8l-1.2 1.2"/><path d="M13.4 10.6a3.4 3.4 0 0 0-5-.3l-2.2 2.2a3.4 3.4 0 0 0 4.8 4.8l1.2-1.2"/>',

        'arrow-left' => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
        'arrow-right' => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'arrow-up' => '<path d="M12 19V5M6 11l6-6 6 6"/>',
        'arrow-down' => '<path d="M12 5v14M6 13l6 6 6-6"/>',
        'chevron-down' => '<path d="m6 9 6 6 6-6"/>',
        'chevron-right' => '<path d="m9 6 6 6-6 6"/>',

        'plug' => '<path d="M9.5 3v5M14.5 3v5"/><path d="M6.5 8h11v3.2a5.5 5.5 0 0 1-11 0z"/><path d="M12 16.7V21"/>',
        'unplug' => '<path d="M6.5 8h11v3.2a5.5 5.5 0 0 1-11 0z" opacity=".55"/><path d="M12 16.7V21M9.5 3v5M14.5 3v5"/><path d="m4 4 16 16"/>',
        'refresh' => '<path d="M20 11a8 8 0 0 0-13.7-4.9L3 9"/><path d="M4 13a8 8 0 0 0 13.7 4.9L21 15"/><path d="M3 4.5V9h4.5M21 19.5V15h-4.5"/>',
        'sync' => '<path d="M4 8h13l-3-3M20 16H7l3 3"/>',
        'expand' => '<path d="M4 9V5.5A1.5 1.5 0 0 1 5.5 4H9M15 4h3.5A1.5 1.5 0 0 1 20 5.5V9M20 15v3.5a1.5 1.5 0 0 1-1.5 1.5H15M9 20H5.5A1.5 1.5 0 0 1 4 18.5V15"/>',
        'collapse' => '<path d="M9 4v3.5A1.5 1.5 0 0 1 7.5 9H4M20 9h-3.5A1.5 1.5 0 0 1 15 7.5V4M15 20v-3.5a1.5 1.5 0 0 1 1.5-1.5H20M4 15h3.5A1.5 1.5 0 0 1 9 16.5V20"/>',

        'upload' => '<path d="M12 16V4M7.5 8.5 12 4l4.5 4.5"/><path d="M4 15v3.5A1.5 1.5 0 0 0 5.5 20h13a1.5 1.5 0 0 0 1.5-1.5V15"/>',
        'download' => '<path d="M12 4v12M7.5 11.5 12 16l4.5-4.5"/><path d="M4 15v3.5A1.5 1.5 0 0 0 5.5 20h13a1.5 1.5 0 0 0 1.5-1.5V15"/>',
        'transfer' => '<path d="M4 8.5h12l-3.2-3.2M20 15.5H8l3.2 3.2"/>',

        'edit' => '<path d="M16.4 4.6a2 2 0 0 1 2.9 2.8L8.6 18.1l-3.8 1 1-3.8z"/>',
        'eye' => '<path d="M2.6 12S6 5.8 12 5.8 21.4 12 21.4 12 18 18.2 12 18.2 2.6 12 2.6 12z"/><circle cx="12" cy="12" r="2.8"/>',
        'eye-off' => '<path d="M9.4 5.9A9.3 9.3 0 0 1 12 5.6c6 0 9.4 6.2 9.4 6.2a17 17 0 0 1-2.7 3.5M6.4 7.7A16.6 16.6 0 0 0 2.6 11.8s3.4 6.2 9.4 6.2a9 9 0 0 0 3.5-.7"/><path d="M10 10a2.8 2.8 0 0 0 3.9 3.9M4 4l16 16"/>',
        'copy' => '<rect x="9" y="9" width="11" height="11" rx="1.6"/><path d="M15.5 5.8A1.8 1.8 0 0 0 13.7 4H5.8A1.8 1.8 0 0 0 4 5.8v7.9a1.8 1.8 0 0 0 1.8 1.7"/>',
        'scissors' => '<circle cx="6.5" cy="6.5" r="2.5"/><circle cx="6.5" cy="17.5" r="2.5"/><path d="M8.6 8.2 20 18M20 6 8.6 15.8"/>',
        'clipboard' => '<rect x="7" y="4.5" width="10" height="16" rx="1.6"/><path d="M9.8 4.5V3.6a1 1 0 0 1 1-1h2.4a1 1 0 0 1 1 1v.9z"/>',
        'trash' => '<path d="M4.5 6.8h15M9.8 6.8V4.9a1 1 0 0 1 1-1h2.4a1 1 0 0 1 1 1v1.9"/><path d="M6.6 6.8 7.5 19a1.5 1.5 0 0 0 1.5 1.4h6a1.5 1.5 0 0 0 1.5-1.4l.9-12.2"/><path d="M10.4 10.5v6M13.6 10.5v6"/>',
        'rename' => '<path d="M4 7V5.5A1.5 1.5 0 0 1 5.5 4h13A1.5 1.5 0 0 1 20 5.5V7M12 4v16M9.4 20h5.2"/>',
        'shield' => '<path d="M12 3.2 5 6v5.4c0 4.2 2.9 7.6 7 9.4 4.1-1.8 7-5.2 7-9.4V6z"/><path d="m9.2 12 2 2 3.6-3.8"/>',
        'key' => '<circle cx="8" cy="14" r="4"/><path d="m10.9 11.1 8-8M17 5l2 2M15 7l2 2"/>',
        'lock' => '<rect x="4.8" y="10.4" width="14.4" height="9.6" rx="1.8"/><path d="M8.4 10.4V7.8a3.6 3.6 0 1 1 7.2 0v2.6"/>',
        'unlock' => '<rect x="4.8" y="10.4" width="14.4" height="9.6" rx="1.8"/><path d="M8.4 10.4V7.8a3.6 3.6 0 0 1 7-1.2"/>',
        'info' => '<circle cx="12" cy="12" r="8.6"/><path d="M12 11.2v5M12 8.2v.5"/>',
        'alert' => '<path d="M12 4.3 2.9 19.6h18.2z"/><path d="M12 10v4M12 17v.5"/>',
        'check' => '<path d="m4.5 12.6 5 5 10-11"/>',
        'x' => '<path d="M6 6l12 12M18 6 6 18"/>',
        'save' => '<path d="M5.5 4h10.2L20 8.3v11.2a1.5 1.5 0 0 1-1.5 1.5h-13A1.5 1.5 0 0 1 4 19.5v-14A1.5 1.5 0 0 1 5.5 4z"/><path d="M7.8 4v5h8V4M7.8 20.5V14h8.4v6.5"/>',
        'search' => '<circle cx="11" cy="11" r="6.6"/><path d="m16 16 4.4 4.4"/>',
        'keyboard' => '<rect x="2.8" y="6" width="18.4" height="12" rx="1.8"/><path d="M6.6 9.5h.5M10 9.5h.5M13.4 9.5h.5M16.8 9.5h.5M6.6 12.6h.5M10 12.6h.5M13.4 12.6h.5M16.8 12.6h.5M8.6 15.6h6.8"/>',
        'broom' => '<path d="m16.8 4.6-6.4 6.4M8 12.6l3.4 3.4"/><path d="M13.6 8.2 5.4 16.4a2 2 0 0 0-.5 2l.5 2 2 .5a2 2 0 0 0 2-.5l8.2-8.2z"/>',
        'terminal' => '<rect x="3" y="4.5" width="18" height="15" rx="1.8"/><path d="m7.6 10 2.4 2.2-2.4 2.2M12.8 15h3.6"/>',
        'server' => '<rect x="3.4" y="4.4" width="17.2" height="6" rx="1.5"/><rect x="3.4" y="13.6" width="17.2" height="6" rx="1.5"/><path d="M6.8 7.4h.5M6.8 16.6h.5"/>',
        'cloud' => '<path d="M7.2 18.8A4.2 4.2 0 0 1 7 10.4a5.6 5.6 0 0 1 10.7 1.5 3.9 3.9 0 0 1-.6 7z"/>',
        'clock' => '<circle cx="12" cy="12" r="8.6"/><path d="M12 7.4V12l3 1.8"/>',
        'ruler' => '<path d="M4 14.8 14.8 4l5.2 5.2L9.2 20z"/><path d="m8.2 9.4 1.6 1.6M10.8 6.8l1.6 1.6M5.6 12l1.6 1.6"/>',
        'sort' => '<path d="M7 5v14M4.2 16.2 7 19l2.8-2.8M17 19V5M14.2 7.8 17 5l2.8 2.8"/>',
        'columns' => '<rect x="3.4" y="4.6" width="17.2" height="14.8" rx="1.6"/><path d="M12 4.6v14.8"/>',
    ];

    public static function get(string $name): string
    {
        return self::PATHS[$name] ?? self::PATHS['file'];
    }

    /** @return array<string,string> */
    public static function all(): array
    {
        return self::PATHS;
    }
}
