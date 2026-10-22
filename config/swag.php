<?php

return [

    // Where a Docker install keeps everything that must survive an upgrade (db, media, backups, logs).
    'data_path' => env('SWAG_DATA_PATH', base_path('data')),

    'media' => [
        // Per-file upload limit in kilobytes (25 MB).
        'max_kb' => (int) env('SWAG_MEDIA_MAX_KB', 25600),

        // Extensions that are never accepted, in any position of the file name.
        // Executables and scripts must be uploaded inside a zip instead.
        'blocked_extensions' => [
            // Native executables and installers.
            'exe', 'com', 'bat', 'cmd', 'scr', 'msi', 'msp', 'msix', 'appx', 'dll', 'cpl',
            'msc', 'pif', 'app', 'dmg', 'apk', 'ipa', 'deb', 'rpm', 'run', 'command',
            // Shells and scripting runtimes.
            'ps1', 'psm1', 'vbs', 'vbe', 'vb', 'wsf', 'wsh', 'wsc', 'ws', 'hta', 'jse',
            'js', 'mjs', 'cjs', 'jar', 'jnlp', 'sh', 'bash', 'pl', 'py', 'rb', 'cgi',
            'scpt', 'ahk',
            // PHP, including the variants that bypass a bare "php" entry.
            'php', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'inc',
            // Shortcut and config types the OS acts on when opened.
            'lnk', 'url', 'scf', 'desktop', 'reg', 'chm', 'htaccess',
            // Container formats the OS mounts on open.
            'iso', 'img', 'vhd',
        ],

        // MIME types the browser may show or play inline. Images display inside a page; audio
        // and video play in the new tab their link opens. Everything else, PDFs included,
        // downloads. Keep this list to types that cannot execute: inline responses skip the
        // sandbox CSP so the browser's media players work.
        'inline_mimes' => [
            'image/png', 'image/jpeg', 'image/gif', 'image/webp',
            'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav',
            'video/mp4', 'video/webm', 'video/quicktime',
        ],
    ],

    // On a fresh Docker install the entrypoint runs swag:first-admin, which creates this admin.
    // Leave the password empty to have one generated and printed once to the container logs.
    'first_admin' => [
        'email' => env('SWAG_ADMIN_EMAIL', ''),
        'name' => env('SWAG_ADMIN_NAME', 'Admin'),
        'password' => env('SWAG_ADMIN_PASSWORD', ''),
    ],

];
