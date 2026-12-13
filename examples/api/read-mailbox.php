<?php

declare(strict_types=1);

use Phore\MailClient\MailClient;

/** @var MailClient $client Configuration and verified-TLS connection from the shared example. */
$client = require __DIR__ . '/connect-mail-client.php';

// Headers first; fixed scope can be combined with additional user search criteria.
$search = $client->search('INBOX', [
    'scope' => ['participants' => ['contact@example.org']],
    'subject' => 'Unterlagen',
]);

foreach ($search['messages'] as $message) {
    $page = $client->readBody($message['id']);
    echo $message['subject'], "\n", $page['content'];

    // Read another page only when the task needs the remaining text.
    if ($page['hasMore']) {
        $next = $client->readBody($message['id'], $page['nextCursor']);
        echo $next['content'];
    }
}

// Empty pages can still have more UID ranges. Drain the search when the task
// requires completeness; nextCursor belongs to the same query and client instance.
if ($search['hasMore']) {
    $older = $client->search('INBOX', [
        'scope' => ['participants' => ['contact@example.org']],
        'subject' => 'Unterlagen',
    ], $search['nextCursor']);
    echo count($older['messages']), " older matches\n";
}
