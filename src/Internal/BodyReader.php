<?php
declare(strict_types=1);

namespace Phore\MailClient\Internal;

use Closure;
use RuntimeException;

/** @internal One transient incremental MIME text reader, owned by a MailClient cursor. */
final class BodyReader
{
    private int $partIndex = 0;
    private int $wireOffset = 0;
    private int $decodedOffset = 0;
    private int $totalBytes = 0;
    private string $pending = '';
    private bool $previousCr = false;
    private mixed $stream = null;
    private array $filters = [];
    private ?HtmlText $html = null;

    /** @param list<array<string,mixed>> $parts Selected plain parts or HTML fallback parts. */
    public function __construct(private array $parts, private Closure $fetch)
    {
    }

    /** @return array{content:string,hasMore:bool,bytesRead:int,stopReason:string} */
    public function page(int $lineCount, int $maxBytes, int $maxReadBytes): array
    {
        $used = 0;
        $reason = 'page';
        while (true) {
            $length = $this->windowLength($lineCount, $maxBytes);
            $complete = $this->partIndex >= count($this->parts);
            if ($length !== null || $complete) {
                $length ??= strlen($this->pending);
                $content = substr($this->pending, 0, $length);
                $this->pending = substr($this->pending, $length);
                $more = !$complete || $this->pending !== '';
                return ['content' => $content, 'hasMore' => $more, 'bytesRead' => $used,
                    'stopReason' => $more ? 'page' : 'end'];
            }
            $remaining = $maxReadBytes - $used;
            if ($remaining < 16) {
                $reason = 'read_budget';
                break;
            }
            $part = $this->parts[$this->partIndex];
            if ($this->stream === null) {
                $this->startPart($part);
            }
            $amount = min(2048, intdiv($remaining, 8), max(0, $part['size'] - $this->wireOffset));
            if ($amount > 0) {
                $raw = ($this->fetch)($part['part'], $this->wireOffset, $amount);
                if (strlen($raw) !== $amount) {
                    throw new RuntimeException('Truncated MIME part during paginated body read: ' . $part['part']);
                }
                $this->wireOffset += strlen($raw);
                $used += strlen($raw);
                $this->writeDecoded($raw);
            }
            $final = $this->wireOffset >= $part['size'];
            if ($final) {
                foreach ($this->filters as $filter) {
                    $this->checked(static fn () => stream_filter_remove($filter));
                }
                $this->filters = [];
            }
            $end = ftell($this->stream);
            if ($end === false || fseek($this->stream, $this->decodedOffset) !== 0) {
                throw new RuntimeException('Unable to read MIME decoder output.');
            }
            $decoded = stream_get_contents($this->stream);
            if ($decoded === false) {
                throw new RuntimeException('Unable to read decoded MIME text.');
            }
            $this->decodedOffset = $end;
            $used += strlen($decoded);
            $this->totalBytes += $amount + strlen($decoded);
            if ($this->totalBytes > 25000000 || $used > $maxReadBytes) {
                throw new RuntimeException('Mailbox body decoding exceeded its explicit byte budget.');
            }
            // Normalisiere CRLF über Abrufgrenzen hinweg, ohne Text oder Quotes zu entfernen.
            $normalized = '';
            foreach (str_split($decoded) as $character) {
                if ($this->previousCr && $character === "\n") {
                    $this->previousCr = false;
                    continue;
                }
                $this->previousCr = $character === "\r";
                $normalized .= $this->previousCr ? "\n" : $character;
            }
            $this->pending .= $this->html?->feed($normalized, $final) ?? $normalized;
            if ($final) {
                fclose($this->stream);
                $this->stream = null;
                $this->html = null;
                $this->wireOffset = 0;
                $this->decodedOffset = 0;
                $this->previousCr = false;
                $this->partIndex++;
                if ($this->partIndex < count($this->parts)) {
                    $this->pending .= "\n";
                }
            }
        }
        $length = $this->windowLength($lineCount, $maxBytes) ?? strlen($this->pending);
        $content = substr($this->pending, 0, $length);
        $this->pending = substr($this->pending, $length);
        return ['content' => $content, 'hasMore' => true, 'bytesRead' => $used, 'stopReason' => $reason];
    }

    private function windowLength(int $lineCount, int $maxBytes): ?int
    {
        $offset = 0;
        for ($line = 0; $line < $lineCount; $line++) {
            $newline = strpos($this->pending, "\n", $offset);
            if ($newline === false) {
                $offset = 0;
                break;
            }
            $offset = $newline + 1;
        }
        if ($offset > 0 && $offset <= $maxBytes) {
            return $offset;
        }
        if (strlen($this->pending) >= $maxBytes) {
            $prefix = mb_strcut($this->pending, 0, $maxBytes, 'UTF-8');
            if ($prefix === '') {
                throw new RuntimeException('Body output budget cannot fit one UTF-8 character.');
            }
            return strlen($prefix);
        }
        return null;
    }

    private function startPart(array $part): void
    {
        $this->stream = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($this->stream === false) {
            throw new RuntimeException('Cannot allocate transient MIME decoder.');
        }
        $encoding = strtoupper($part['encoding']);
        if (in_array($encoding, ['BASE64', 'QUOTED-PRINTABLE'], true)) {
            $this->filters[] = $this->checked(fn () => stream_filter_append(
                $this->stream,
                $encoding === 'BASE64' ? 'convert.base64-decode' : 'convert.quoted-printable-decode',
                STREAM_FILTER_WRITE,
            ));
        } elseif (!in_array($encoding, ['7BIT', '8BIT', 'BINARY', ''], true)) {
            throw new RuntimeException('Unsupported MIME transfer encoding: ' . $encoding);
        }
        $charset = $part['charset'] ?: 'UTF-8';
        if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $charset)) {
            throw new RuntimeException('Invalid MIME charset.');
        }
        $this->filters[] = $this->checked(fn () => stream_filter_append(
            $this->stream, 'convert.iconv.' . $charset . '.UTF-8', STREAM_FILTER_WRITE,
        ));
        $this->html = $part['type'] === 'text/html' ? new HtmlText() : null;
    }

    private function writeDecoded(string $raw): void
    {
        if (fseek($this->stream, 0, SEEK_END) !== 0) {
            throw new RuntimeException('Cannot append MIME decoder output.');
        }
        $written = $this->checked(fn () => fwrite($this->stream, $raw));
        if ($written !== strlen($raw)) {
            throw new RuntimeException('Incomplete MIME decoder write.');
        }
    }

    private function checked(Closure $operation): mixed
    {
        set_error_handler(static function (int $severity, string $message): never {
            throw new RuntimeException('MIME text conversion failed: invalid encoding or charset.');
        });
        try {
            $result = $operation();
            if ($result === false) {
                throw new RuntimeException('MIME text conversion failed.');
            }
            return $result;
        } finally {
            restore_error_handler();
        }
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            // A caller may intentionally stop before EOF; do not flush an incomplete encoded tail.
            set_error_handler(static fn (): bool => true);
            try {
                fclose($this->stream);
            } finally {
                restore_error_handler();
            }
        }
    }
}
