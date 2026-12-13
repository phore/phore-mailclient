<?php
declare(strict_types=1);
namespace Phore\MailClient\Internal;

use RuntimeException;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;

/** @internal Uses Webklex's pure PHP protocol with explicit UID and PEEK commands. */
final class ImapTransport implements SyncTransport, PagedTransport
{
    private Client $client;
    private ImapProtocol $protocol;
    private array $permanentFlags = [];
    public function __construct(string $host, string $username, #[\SensitiveParameter] string $password, int $port)
    {
        $this->client = (new ClientManager())->make([
            'host' => $host, 'port' => $port, 'username' => $username, 'password' => $password,
            'protocol' => 'imap', 'encryption' => 'ssl', 'validate_cert' => true, 'timeout' => 30,
        ]);
        try {
            @$this->client->connect(); $protocol = $this->client->getConnection();
            if (!$protocol instanceof ImapProtocol) { throw new RuntimeException('Pure PHP IMAP required.'); }
            $this->protocol = $protocol;
        } catch (\Throwable $error) {
            // Keep diagnostic types, never server text, credentials or a sensitive trace.
            $types = [$error::class]; $cause = $error->getPrevious();
            while ($cause !== null && count($types) < 4) { $types[] = $cause::class; $cause = $cause->getPrevious(); }
            throw new RuntimeException('IMAP connection failed: ' . implode(' / ',$types));
        }
    }
    public function select(string $folder, bool $write = false): array
    {
        Headers::validate($folder);
        $wire = mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8');
        $response = $write ? $this->protocol->selectFolder($wire) : $this->protocol->examineFolder($wire);
        $status = $response->validatedData();
        if (!isset($status['uidvalidity'])) { throw new RuntimeException('Server omitted UIDVALIDITY.'); }
        $this->permanentFlags = [];
        if (preg_match('/\[PERMANENTFLAGS\s+\(([^)]*)\)\]/i', self::lines($response), $m)) {
            $this->permanentFlags = preg_split('/\s+/', trim($m[1]));
        }
        return $status;
    }
    public function folderExists(string $folder): bool
    {
        Headers::validate($folder);
        $wire = mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8');
        return array_key_exists($wire, $this->protocol->folders('', $wire)->validatedData());
    }
    public function createFolder(string $folder): void
    {
        Headers::validate($folder);
        $wire = mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8');
        $folders = $this->protocol->folders('', '*')->validatedData();
        $delimiter = null;
        foreach ($folders as $metadata) {
            if (isset($metadata['delimiter']) && is_string($metadata['delimiter']) && $metadata['delimiter'] !== '') {
                $delimiter = $metadata['delimiter'];
                break;
            }
        }
        if ($delimiter === null || !str_contains($wire, $delimiter)) {
            $this->protocol->createFolder($wire)->validate();
            return;
        }

        $current = '';
        foreach (explode($delimiter, $wire) as $segment) {
            $current = $current === '' ? $segment : $current . $delimiter . $segment;
            if (array_key_exists($current, $folders)) { continue; }
            try { $this->protocol->createFolder($current)->validate(); }
            catch (\Throwable $error) {
                $displayName = mb_convert_encoding($current, 'UTF-8', 'UTF7-IMAP');
                throw new RuntimeException(sprintf('Unable to create IMAP folder "%s" while provisioning "%s".', $displayName, $folder), 0, $error);
            }
            $folders[$current] = ['delimiter' => $delimiter, 'flags' => []];
        }
    }
    public function search(array $criteria): array
    {
        $tokens = [];
        foreach ($criteria as $key => $value) {
            if ($key === 'after') { $tokens[] = 'UID'; $tokens[] = ((int)$value + 1) . ':*'; }
            elseif ($key === 'messageId') { $tokens[] = 'HEADER'; $tokens[] = 'Message-ID'; $tokens[] = $this->protocol->escapeString(Headers::validate($value)); }
            elseif ($key === 'uidRange') {
                if (!is_array($value) || count($value) !== 2 || !is_int($value[0]) || !is_int($value[1])
                    || $value[0] < 1 || $value[1] < $value[0] || $value[1] > 4294967295) {
                    throw new \InvalidArgumentException('Invalid bounded UID search range.');
                }
                $tokens[] = 'UID';
                $tokens[] = $value[0] . ':' . $value[1];
            } elseif ($key === 'query') {
                $tokens = [...$tokens, ...SearchQuery::tokens(
                    SearchQuery::normalize($value),
                    fn (string $text): string => $this->protocol->escapeString($text),
                )];
            } else { throw new \InvalidArgumentException('Unsupported search criterion.'); }
        }
        if (isset($criteria['query']) && preg_match('/[^\\x00-\\x7f]/', json_encode($criteria['query'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))) {
            $tokens = ['CHARSET', 'UTF-8', ...$tokens];
        }
        $ids = array_map('intval', $this->protocol->search($tokens ?: ['ALL'])->validatedData());
        sort($ids, SORT_NUMERIC);
        // n:* can include the current highest UID when n exceeds it.
        return array_values(array_filter($ids, static fn(int $id): bool => $id > ($criteria['after'] ?? 0)));
    }
    public function syncFlags(array $uids): array
    {
        if ($uids === []) { return []; }
        if (count($uids) > 100) { throw new \InvalidArgumentException('Sync fetch is limited to 100 UIDs.'); }
        foreach ($uids as $uid) {
            if (!is_int($uid) || $uid < 1 || $uid > 4294967295) { throw new \InvalidArgumentException('Invalid sync UID.'); }
        }
        $response = $this->protocol->requestAndResponse('UID FETCH', [implode(',', $uids), '(UID FLAGS)'], true);
        $response->validate();
        $wire = implode('', $response->getResponse());
        if (strlen($wire) > 1000000) { throw new RuntimeException('Sync flag response exceeds byte limit.'); }
        $result = [];
        foreach ($uids as $uid) {
            try { $data = ImapTokens::fetch($wire, $uid); }
            catch (RuntimeException $error) {
                if ($error->getMessage() === 'Message no longer exists.') { continue; }
                throw $error;
            }
            if (!isset($data['FLAGS']) || !is_array($data['FLAGS'])) { throw new RuntimeException('Server omitted sync flags.'); }
            $result[$uid] = $data['FLAGS'];
        }
        return $result;
    }
    public function metadata(int $uid): array
    {
        return $this->fetch($uid,'UID FLAGS RFC822.SIZE BODYSTRUCTURE');
    }
    public function part(int $uid, string $section, int $maxBytes): string
    {
        if ($maxBytes < 1 || !preg_match('/^(HEADER|[1-9][0-9]*(?:\.[1-9][0-9]*)*)$/D', $section)) { throw new \InvalidArgumentException('Invalid part request.'); }
        $data = $this->fetch($uid,'UID BODY.PEEK[' . $section . ']<0.' . ($maxBytes + 1) . '>');
        foreach ($data as $key => $value) {
            if (str_starts_with(strtoupper((string)$key), 'BODY[')) {
                if (!is_string($value) || strlen($value) > $maxBytes) { throw new RuntimeException('MIME part exceeds byte limit.'); }
                return $value;
            }
        }
        throw new RuntimeException('Server did not return the requested MIME part.');
    }
    public function readPart(int $uid, string $section, int $offset, int $length): string
    {
        if ($offset < 0 || $length < 1 || $length > 1048576
            || !preg_match('/^[1-9][0-9]*(?:\.[1-9][0-9]*)*$/D', $section)) {
            throw new \InvalidArgumentException('Invalid partial MIME section, offset or length.');
        }
        $data = $this->fetch($uid, 'UID BODY.PEEK[' . $section . ']<' . $offset . '.' . $length . '>');
        foreach ($data as $key => $value) {
            if (str_starts_with(strtoupper((string) $key), 'BODY[')) {
                if (!is_string($value) || strlen($value) > $length) {
                    throw new RuntimeException('Partial MIME response exceeds requested byte count.');
                }
                return $value;
            }
        }
        throw new RuntimeException('Server omitted requested partial MIME section: ' . $section);
    }

    public function checkAccess(string $folder): array
    {
        $this->select($folder);
        $capabilities = array_map('strtoupper', $this->protocol->getCapabilities()->validatedData());
        $result = ['read' => true, 'write' => null, 'append' => null, 'flags' => null,
            'reason' => 'Server does not advertise ACL; write permissions are unknown.'];
        if (!in_array('ACL', $capabilities, true)) {
            return $result;
        }
        $wire = $this->protocol->escapeString(mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8'));
        $response = $this->protocol->requestAndResponse('MYRIGHTS', [$wire], true);
        $response->validate();
        if (!preg_match('/^\* MYRIGHTS\s+(?:"(?:[^"\\\\]|\\\\.)*"|\S+)\s+([a-z]*)\s*$/mi',
            self::lines($response), $match)) {
            $result['reason'] = 'Server omitted a usable MYRIGHTS response.';
            return $result;
        }
        $rights = $match[1];
        $result['append'] = str_contains($rights, 'i');
        $result['flags'] = str_contains($rights, 'w') && str_contains($rights, 's');
        $result['write'] = $result['append'] || $result['flags'];
        $result['reason'] = null;
        return $result;
    }

    private function fetch(int $uid, string $fields): array
    {
        // Webklex 6.2 misparses quoted strings immediately followed by ')'.
        // Keep its command/TLS engine but parse FETCH payloads without that loss.
        $response = $this->protocol->requestAndResponse('UID FETCH',[(string)$uid,'(' . $fields . ')'],true);
        $response->validate();
        return ImapTokens::fetch(implode('',$response->getResponse()),$uid);
    }
    public function append(string $folder, string $mime): void
    { $this->protocol->appendMessage(mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8'), $mime, ['\\Draft'])->validate(); }
    public function flag(int $uid, string $flag, bool $add): void
    {
        $known = in_array(strtolower($flag), array_map('strtolower', $this->permanentFlags), true);
        if (!$known && (str_starts_with($flag, '\\') || !in_array('\\*', $this->permanentFlags, true))) { throw new RuntimeException('Server does not support this permanent flag.'); }
        $this->protocol->store([$flag], $uid, mode: $add ? '+' : '-')->validate();
    }
    public function move(int $uid, string $folder): array
    {
        $capabilities = array_map('strtoupper', $this->protocol->getCapabilities()->validatedData());
        if (!in_array('MOVE', $capabilities, true) || !in_array('UIDPLUS', $capabilities, true)) { throw new RuntimeException('MOVE and UIDPLUS are required for safe trash operations.'); }
        // Do NOT use Webklex::moveMessage(), which falls back to COPY/DELETE/EXPUNGE.
        $response = $this->protocol->requestAndResponse('UID MOVE', [(string)$uid, $this->protocol->escapeString(mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8'))], true);
        $response->validate();
        if (!preg_match('/\[COPYUID\s+(\d+)\s+' . $uid . '\s+(\d+)\]/i', self::lines($response), $m)) {
            throw new RuntimeException('MOVE completed without a usable destination reference; resynchronize the folder.');
        }
        return [(int)$m[1], (int)$m[2]];
    }
    private static function lines(Response $response): string
    {
        $strings = []; $walk = static function ($value) use (&$walk, &$strings): void {
            if (is_array($value)) { foreach ($value as $v) { $walk($v); } } elseif (is_string($value)) { $strings[] = $value; }
        };
        $walk($response->getResponse()); $walk($response->data());
        return implode("\n", $strings);
    }
}
