<?php
declare(strict_types=1);

namespace Phore\MailClient\Internal;

use InvalidArgumentException;
use Phore\MailClient\EmailAddress;

/** @internal Structured search; application scope is always an additional AND. */
final class SearchQuery
{
    public static function normalize(array $query, int $depth = 0): array
    {
        if ($depth > 4) {
            throw new InvalidArgumentException('Mailbox search scope is too deeply nested.');
        }
        $result = [];
        foreach ($query as $key => $value) {
            if (in_array($key, ['from', 'to', 'cc', 'bcc', 'recipients', 'participants'], true)) {
                if (!is_array($value) || count($value) > 100) {
                    throw new InvalidArgumentException('Mailbox search address list is invalid: ' . $key);
                }
                $result[$key] = [];
                foreach ($value as $address) {
                    if (!is_string($address)) {
                        throw new InvalidArgumentException('Mailbox search address must be a string: ' . $key);
                    }
                    $result[$key][] = strtolower(EmailAddress::parse($address)->getAddress());
                }
                $result[$key] = array_values(array_unique($result[$key]));
                sort($result[$key], SORT_STRING);
            } elseif (in_array($key, ['since', 'before'], true)) {
                if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)
                    || \DateTimeImmutable::createFromFormat('!Y-m-d', $value)?->format('Y-m-d') !== $value) {
                    throw new InvalidArgumentException('Mailbox search date must be YYYY-MM-DD: ' . $key);
                }
                $result[$key] = $value;
            } elseif (in_array($key, ['subject', 'messageId', 'inReplyTo'], true)) {
                if (!is_string($value) || strlen($value) > 512) {
                    throw new InvalidArgumentException('Mailbox search text is invalid: ' . $key);
                }
                $result[$key] = Headers::validate($value);
            } elseif ($key === 'scope' && is_array($value)) {
                $result[$key] = self::normalize($value, $depth + 1);
            } else {
                throw new InvalidArgumentException('Unsupported mailbox search field: ' . (string) $key);
            }
        }
        ksort($result);
        return $result;
    }

    /** Server address searches are substrings; verify parsed addresses before returning a hit. */
    public static function matches(array $message, array $query): bool
    {
        foreach ($query as $key => $value) {
            if ($key === 'scope') {
                if (!self::matches($message, $value)) {
                    return false;
                }
            } elseif (in_array($key, ['from', 'to', 'cc', 'bcc', 'recipients', 'participants'], true)) {
                $addresses = match ($key) {
                    'recipients' => [...$message['to'], ...$message['cc'], ...$message['bcc']],
                    'participants' => [...$message['from'], ...$message['to'], ...$message['cc'], ...$message['bcc']],
                    default => $message[$key],
                };
                if ($value !== [] && array_intersect($value, array_map('strtolower', $addresses)) === []) {
                    return false;
                }
            } elseif ($key === 'subject' && mb_stripos($message['subject'], $value, 0, 'UTF-8') === false) {
                return false;
            } elseif (in_array($key, ['messageId', 'inReplyTo'], true) && $message[$key] !== $value) {
                return false;
            }
        }
        return true;
    }

    /** @return list<string> IMAP tokens; values are escaped by the transport. */
    public static function tokens(array $query, \Closure $escape): array
    {
        $tokens = [];
        foreach ($query as $key => $value) {
            if ($key === 'scope') {
                $tokens = [...$tokens, ...self::tokens($value, $escape)];
            } elseif (in_array($key, ['from', 'to', 'cc', 'bcc', 'recipients', 'participants'], true)) {
                $fields = match ($key) {
                    'recipients' => ['TO', 'CC', 'BCC'],
                    'participants' => ['FROM', 'TO', 'CC', 'BCC'],
                    default => [strtoupper($key)],
                };
                $terms = [];
                foreach ($value as $address) {
                    foreach ($fields as $field) {
                        $terms[] = $field . ' ' . $escape($address);
                    }
                }
                if ($terms !== []) {
                    $group = array_shift($terms);
                    foreach ($terms as $term) {
                        $group = 'OR (' . $group . ') (' . $term . ')';
                    }
                    $tokens[] = '(' . $group . ')';
                }
            } elseif (in_array($key, ['since', 'before'], true)) {
                $tokens[] = strtoupper($key);
                $tokens[] = (new \DateTimeImmutable($value))->format('d-M-Y');
            } elseif ($key === 'subject') {
                $tokens = [...$tokens, 'SUBJECT', $escape($value)];
            } elseif (in_array($key, ['messageId', 'inReplyTo'], true)) {
                $tokens = [...$tokens, 'HEADER', $key === 'messageId' ? 'Message-ID' : 'In-Reply-To', $escape($value)];
            }
        }
        return $tokens;
    }
}
