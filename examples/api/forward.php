<?php

declare(strict_types=1);

use Phore\MailClient\MailClient;

$emailId = $argv[1] ?? throw new RuntimeException('Usage: php forward.php <email-id> <recipient>');
$recipient = $argv[2] ?? throw new RuntimeException('Provide the explicit forward recipient.');

/** @var MailClient $client */
$client = require __DIR__ . '/connect-mail-client.php';
$source = $client->peek($emailId);

// From and signature come from mailbox configuration. Forwarding retains the
// source quote; source Bcc never becomes a recipient or quoted address header.
$forward = $client->forward(
    $source,
    to: [$recipient],
    markdown: 'For your information.',
    includeAttachments: true,
);

// Saving renders the full quote and materializes selected attachments within limits.
// It creates a draft; it neither sends nor marks the source Forwarded.
$saved = $client->saveDraft($forward);
echo 'Forward draft saved as ', $saved->id(), "\n";

// Call markForwarded($source) explicitly after the workflow's delivery condition.
