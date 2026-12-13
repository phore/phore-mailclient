<?php
declare(strict_types=1);

namespace Phore\MailClient\Test\Unit;

use Phore\MailClient\Internal\PagedTransport;
use Phore\MailClient\Internal\Reference;
use Phore\MailClient\MailClient;
use PHPUnit\Framework\TestCase;

final class PagedMailboxTest extends TestCase
{
    public function testHeadersAndSearchNeverLoadBodiesAndCheckExactAddresses(): void
    {
        $transport = $this->createMock(PagedTransport::class);
        $transport->method('select')->willReturn(['uidvalidity' => 7, 'uidnext' => 3]);
        $transport->method('metadata')->willReturnCallback(static fn (int $uid): array => [
            'UID' => $uid, 'FLAGS' => [], 'RFC822.SIZE' => 1000000,
            'BODYSTRUCTURE' => ['TEXT', 'PLAIN', ['CHARSET', 'UTF-8'], null, null, '8BIT', 1000000, 1000],
        ]);
        $transport->method('part')->willReturnCallback(static function (int $uid, string $part): string {
            self::assertSame('HEADER', $part);
            $from = $uid === 1 ? 'alice@example.org' : 'evilalice@example.org';
            return "From: $from\r\nTo: me@example.org\r\nSubject: Example\r\n\r\n";
        });
        $transport->expects(self::never())->method('readPart');
        $transport->expects(self::never())->method('flag');
        $transport->expects(self::once())->method('search')->with([
            'uidRange' => [1, 2], 'query' => ['participants' => ['alice@example.org']],
        ])->willReturn([1, 2]);
        $client = new MailClient($transport, 'account');
        $page = $client->search('INBOX', ['participants' => ['alice@example.org']]);
        self::assertCount(1, $page['messages']);
        self::assertSame(['alice@example.org'], $page['messages'][0]['from']);
        self::assertFalse($page['hasMore']);
        $email = $client->peek($page['messages'][0]['id']);
        self::assertSame('Example', $email->subject());
    }

    public function testEncodedUnicodePagesPreserveQuotesWithoutEagerBodyReads(): void
    {
        $text = str_repeat("Grüße aus Köln.\n> Alte Antwort: möglich?\nJa, um 10 Uhr.\n", 30);
        foreach (['8BIT', 'BASE64', 'QUOTED-PRINTABLE'] as $encoding) {
            $raw = match ($encoding) {
                'BASE64' => chunk_split(base64_encode($text), 76, "\r\n"),
                'QUOTED-PRINTABLE' => quoted_printable_encode($text),
                default => $text,
            };
            $transport = $this->createMock(PagedTransport::class);
            $transport->method('select')->willReturn(['uidvalidity' => 7, 'uidnext' => 2]);
            $transport->method('metadata')->willReturn([
                'UID' => 1, 'FLAGS' => [],
                'BODYSTRUCTURE' => ['TEXT', 'PLAIN', ['CHARSET', 'UTF-8'], null, null, $encoding, strlen($raw), 90],
            ]);
            $offsets = [];
            $transport->method('readPart')->willReturnCallback(
                static function (int $uid, string $section, int $offset, int $length) use ($raw, &$offsets): string {
                    self::assertSame('1', $section);
                    $offsets[] = [$offset, $length];
                    return substr($raw, $offset, $length);
                },
            );
            $transport->expects(self::never())->method('part');
            $transport->expects(self::never())->method('flag');
            $client = new MailClient($transport, 'account');
            $id = (new Reference('account', 'INBOX', 7, 1))->encode();
            $cursor = null;
            $actual = '';
            $calls = 0;
            do {
                $page = $client->readBody($id, $cursor, lineCount: 2, maxBytes: 23, maxReadBytes: 1024);
                self::assertLessThanOrEqual(23, strlen($page['content']));
                self::assertLessThanOrEqual(1024, $page['bytesRead']);
                self::assertSame(1, preg_match('//u', $page['content']));
                if ($calls === 0) {
                    self::assertTrue($page['hasMore']);
                    self::assertLessThan(strlen($raw), array_sum(array_column($offsets, 1)));
                }
                $actual .= $page['content'];
                $cursor = $page['nextCursor'];
                $calls++;
                self::assertLessThan(500, $calls);
            } while ($page['hasMore']);
            self::assertSame($text, $actual, $encoding);
        }
    }

    public function testHtmlOnlyBodyRetainsNestedQuotesAndInlineAnswers(): void
    {
        $html = '<html><head><style>body{color:red}</style></head><body><p>Hallo &amp; Grüße</p>'
            . '<blockquote>Alte Frage<blockquote>Ältere Frage</blockquote></blockquote>'
            . '<p>Antwort dazwischen</p><p><a href="https://example.org/doc">Unterlagen</a></p><p>Weitergeleitete Nachricht</p></body></html>';
        $transport = $this->createMock(PagedTransport::class);
        $transport->method('select')->willReturn(['uidvalidity' => 7, 'uidnext' => 2]);
        $transport->method('metadata')->willReturn([
            'UID' => 1, 'FLAGS' => [],
            'BODYSTRUCTURE' => ['TEXT', 'HTML', ['CHARSET', 'UTF-8'], null, null, '8BIT', strlen($html), 1],
        ]);
        $transport->method('readPart')->willReturnCallback(
            static fn (int $uid, string $section, int $offset, int $length): string => substr($html, $offset, $length),
        );
        $client = new MailClient($transport, 'account');
        $id = (new Reference('account', 'INBOX', 7, 1))->encode();
        $cursor = null;
        $actual = '';
        do {
            $page = $client->readBody($id, $cursor, lineCount: 1, maxBytes: 7, maxReadBytes: 1024);
            $actual .= $page['content'];
            $cursor = $page['nextCursor'];
        } while ($page['hasMore']);
        self::assertSame(
            "Hallo & Grüße\n> Alte Frage\n> > Ältere Frage\nAntwort dazwischen\nUnterlagen <https://example.org/doc>\nWeitergeleitete Nachricht\n",
            $actual,
        );
    }

    public function testCursorCannotReadAnotherMessageAndChecksUidValidity(): void
    {
        $transport = $this->createMock(PagedTransport::class);
        $transport->method('select')->willReturn(['uidvalidity' => 7, 'uidnext' => 3]);
        $transport->method('metadata')->willReturn([
            'UID' => 1, 'FLAGS' => [],
            'BODYSTRUCTURE' => ['TEXT', 'PLAIN', ['CHARSET', 'UTF-8'], null, null, '8BIT', 100, 1],
        ]);
        $transport->method('readPart')->willReturnCallback(
            static fn (int $uid, string $section, int $offset, int $length): string => str_repeat('x', $length),
        );
        $client = new MailClient($transport, 'account');
        $first = (new Reference('account', 'INBOX', 7, 1))->encode();
        $second = (new Reference('account', 'INBOX', 7, 2))->encode();
        $page = $client->readBody($first, maxBytes: 4);
        $this->expectException(\InvalidArgumentException::class);
        $client->readBody($second, $page['nextCursor']);
    }

    public function testAccessCheckDoesNotCreateConfiguredFolders(): void
    {
        $transport = $this->createMock(PagedTransport::class);
        $transport->expects(self::never())->method('createFolder');
        $transport->method('checkAccess')->with('Drafts')->willReturn([
            'read' => true, 'write' => null, 'append' => null, 'flags' => null, 'reason' => 'No ACL',
        ]);
        $client = new MailClient($transport, 'account', managedFolders: ['review' => 'Review']);
        self::assertNull($client->checkAccess(['Drafts'])['Drafts']['append']);
    }
}
