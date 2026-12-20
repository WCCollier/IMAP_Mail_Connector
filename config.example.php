<?php
/*
 * EXAMPLE ONLY: every credential here is fake. Do not upload this file as it is.
 * Create the real file with:  php bin/mailapi-admin.php init
 * The real file is ~/mailapi-private/config.php, mode 600, outside the web root.
 * The admin tool rewrites it, so comments you add there are lost.
 */
return [
    // Only what differs from the defaults in app/src/Config.php (all are listed in DECISIONS.md).
    'settings' => [
        'imap_server' => '{localhost:993/imap/ssl/novalidate-cert}',
        // 'imap_server' => '{localhost:143/imap/notls}',   // loopback without TLS
        'max_logins_total_hour' => 24,
        // 'read_only_mode' => true,        // emergency switch: refuse every write
        // 'max_uids_per_move' => 200,      // UIDs per batch move, 1 to 500
    ],

    'accounts' => [
        'example-main' => [
            'label' => 'Example main mailbox',
            'username' => 'main@example.com',
            'credentials' => 'client',      // the bot sends X-Mailbox-Password; nothing is stored here
            'redact' => true,               // hide one-time codes and password-reset links (the default)
        ],
        'example-media' => [
            'label' => 'Example media mailbox',
            'username' => 'media@example.org',
            'credentials' => 'stored',
            'password' => 'FAKE-example-password',
            'redact' => false,
            'max_logins_hour' => 6,         // optional, for this mailbox only
            // 'server' => '{localhost:143/imap/notls}',    // optional, for this mailbox only
        ],
    ],

    'tokens' => [
        // Key: token id. Only the SHA-256 of the whole token is stored. These hashes match no token.
        'aaaaaaaaaaaa' => [
            'label' => 'Example main bot',
            'hash' => '0000000000000000000000000000000000000000000000000000000000000001',
            'accounts' => ['example-main'],
            'actions' => ['list', 'read'],  // to allow writes, add 'seen', 'flag', 'move' to this line
            'created' => '2026-01-01',
        ],
        'bbbbbbbbbbbb' => [
            'label' => 'Example media bot',
            'hash' => '0000000000000000000000000000000000000000000000000000000000000002',
            'accounts' => ['example-media'],
            'actions' => ['list', 'read', 'attachment'],
            'created' => '2026-01-01',
            'expires' => 1830297600,        // optional, Unix time
        ],
    ],
];
