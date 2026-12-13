<?php

declare(strict_types=1);

use Phore\MailClient\MailClient;

$emailId = $argv[1] ?? throw new RuntimeException('Usage: php reply.php <email-id>');

/** @var MailClient $client */
$client = require __DIR__ . '/connect-mail-client.php';
$source = $client->peek($emailId);

// Reply-To (otherwise From) becomes To; RFC reply headers and the configured
// signature are retained. The source body is loaded only when the quote is rendered.
$reply = $client->reply(
    $source,
    markdown: "Thanks for your message.\n\nI will get back to you tomorrow.",
);

echo $reply->body()->markdown(), "\n";
$saved = $client->saveDraft($reply);
echo 'Reply draft saved as ', $saved->id(), "\n";

// Saving a draft never marks the source Answered and never sends it.
// Call markAnswered($source) only after the application's actual delivery condition.
// For an agent preview without the complete quote, use readBody() from read-mailbox.php.
