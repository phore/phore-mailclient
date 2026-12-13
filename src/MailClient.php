<?php
declare(strict_types=1);
namespace Phore\MailClient;

use InvalidArgumentException;
use RuntimeException;
use Phore\MailClient\Internal\Headers;
use Phore\MailClient\Internal\ImapTransport;
use Phore\MailClient\Internal\MessageDefaults;
use Phore\MailClient\Internal\Mime;
use Phore\MailClient\Internal\Reference;
use Phore\MailClient\Internal\Transport;
use Phore\MailClient\Internal\SyncTransport;
use Phore\MailClient\Internal\SyncCursor;
use Phore\MailClient\Internal\PagedTransport;
use Phore\MailClient\Internal\SearchQuery;
use Phore\MailClient\Internal\BodyReader;

final class MailClient
{
    public const MODE_AUTOMATIC = 'automatic';
    public const MODE_MANUAL = 'manual';
    private const MAX_BYTES = 25_000_000;
    /** @var array<string,array<string,mixed>> Ephemeral cursors; never persisted mailbox history. */
    private array $pageCursors = [];
    private MessageDefaults $defaults;
    private ?EmailAddress $from;
    private array $automaticActions = [];
    /** @var array<string,string> Application folder alias => exact IMAP folder name. */
    private array $managedFolders = [];
    /** @var array<string,string> Automation status name => IMAP keyword. */
    private array $automationFlags = [];

    /** @internal Inject a transport for deterministic tests. Use connect() in applications. */
    public function __construct(
        private Transport $transport,
        private string $account,
        private string $draftsFolder = 'Drafts',
        private string $trashFolder = 'Trash',
        EmailAddress|string|null $from = null,
        array $messageDefaults = [],
        private string $mode = self::MODE_AUTOMATIC,
        private string $incomingFolder = 'INBOX',
        private string $sentFolder = 'Sent',
        private string $junkFolder = 'Junk',
        array $managedFolders = [],
        array $automationFlags = [],
    ) {
        self::validateMode($mode);
        foreach ([$draftsFolder, $trashFolder, $incomingFolder, $sentFolder, $junkFolder] as $folder) {
            Headers::validate($folder);
            if ($folder === '') { throw new InvalidArgumentException('Mailbox folders must be nonempty.'); }
        }
        $this->incomingFolder = strcasecmp($incomingFolder, 'INBOX') === 0 ? 'INBOX' : $incomingFolder;
        $this->from = is_string($from) ? EmailAddress::parse($from) : $from;
        $this->defaults = new MessageDefaults($messageDefaults);
        $this->managedFolders = self::validateManagedFolders($managedFolders);
        $this->automationFlags = self::validateAutomationFlags($automationFlags);
    }

    public static function connect(
        string $host,
        string $username,
        #[\SensitiveParameter] string $password,
        int $port = 993,
        string $draftsFolder = 'Drafts',
        string $trashFolder = 'Trash',
        EmailAddress|string|null $from = null,
        array $messageDefaults = [],
        string $mode = self::MODE_AUTOMATIC,
        string $incomingFolder = 'INBOX',
        string $sentFolder = 'Sent',
        string $junkFolder = 'Junk',
        array $managedFolders = [],
        array $automationFlags = [],
    ): self {
        Headers::validate($host); Headers::validate($username);
        if ($host === '' || $username === '' || $port < 1 || $port > 65535 || str_contains($host, '://')) { throw new InvalidArgumentException('Invalid IMAP connection settings.'); }
        new MessageDefaults($messageDefaults);
        self::validateMode($mode);
        if (is_string($from)) { $from = EmailAddress::parse($from); }
        return new self(
            new ImapTransport($host,$username,$password,$port),
            hash('sha256',strtolower($host) . ':' . $port . ':' . $username),
            $draftsFolder,
            $trashFolder,
            $from,
            $messageDefaults,
            $mode,
            $incomingFolder,
            $sentFolder,
            $junkFolder,
            $managedFolders,
            $automationFlags,
        );
    }

    public function mode(): string { return $this->mode; }
    public function accountId(): string { return $this->account; }
    public function fromAddress(): ?EmailAddress { return $this->from; }
    public function folder(MailboxFolder $folder): string
    {
        return match ($folder) {
            MailboxFolder::Inbox => $this->incomingFolder,
            MailboxFolder::Sent => $this->sentFolder,
            MailboxFolder::Drafts => $this->draftsFolder,
            MailboxFolder::Trash => $this->trashFolder,
            MailboxFolder::Junk => $this->junkFolder,
        };
    }

    /** Resolve an application folder alias declared under mailbox config managedFolders. */
    public function managedFolder(string $alias): string
    {
        if (!array_key_exists($alias, $this->managedFolders)) {
            throw new InvalidArgumentException(sprintf('Unknown managed folder alias "%s". Define it in mailbox config "managedFolders".', $alias));
        }
        return $this->managedFolders[$alias];
    }

    /** @return array<string,string> Configured managed folder aliases and exact IMAP names. */
    public function managedFolders(): array { return $this->managedFolders; }

    /** @return array<string,string> Configured automation status names and IMAP keywords. */
    public function automationFlags(): array { return $this->automationFlags; }

    /** Changes only future operations. Global changes reset per-action overrides. */
    public function setAutomaticMode(bool $enabled, ?string $action = null): self
    {
        if ($action === null) {
            $this->mode = $enabled ? self::MODE_AUTOMATIC : self::MODE_MANUAL;
            $this->automaticActions = [];
        } else {
            self::validateAction($action); $this->automaticActions[$action] = $enabled;
        }
        return $this;
    }

    public function isAutomatic(?string $action = null): bool
    {
        if ($action !== null) { self::validateAction($action); }
        return $action === null ? $this->mode === self::MODE_AUTOMATIC : ($this->automaticActions[$action] ?? $this->mode === self::MODE_AUTOMATIC);
    }

    private static function validateAction(string $action): void
    { if (!in_array($action,['seen'],true)) { throw new InvalidArgumentException('Unknown automatic action.'); } }

    private static function validateMode(string $mode): void
    { if (!in_array($mode,[self::MODE_AUTOMATIC,self::MODE_MANUAL],true)) { throw new InvalidArgumentException('Mode must be automatic or manual.'); } }

    /** @return array<string,string> */
    private static function validateManagedFolders(array $folders): array
    {
        if (array_is_list($folders) && $folders !== []) { throw new InvalidArgumentException('Managed folders must be an alias-to-folder mapping.'); }
        foreach ($folders as $alias => $folder) {
            if (!is_string($alias) || !preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/D', $alias)) { throw new InvalidArgumentException('Invalid managed folder alias: ' . (string)$alias . '.'); }
            if (!is_string($folder) || $folder === '') { throw new InvalidArgumentException('Invalid managed folder name for alias: ' . $alias . '.'); }
            Headers::validate($folder);
            if (strcasecmp($folder, 'INBOX') === 0) { $folders[$alias] = 'INBOX'; }
        }
        return $folders;
    }

    /** @return array<string,string> */
    private static function validateAutomationFlags(array $flags): array
    {
        if (array_is_list($flags) && $flags !== []) { throw new InvalidArgumentException('Automation flags must be a name-to-IMAP-keyword mapping.'); }
        foreach ($flags as $name => $flag) {
            if (!is_string($name) || $name === '') { throw new InvalidArgumentException('Invalid automation flag name.'); }
            if (!is_string($flag) || !preg_match('/^[A-Za-z0-9$][A-Za-z0-9$_.-]{0,63}$/D', $flag)) { throw new InvalidArgumentException('Invalid automation IMAP keyword for: ' . (string)$name . '.'); }
        }
        return $flags;
    }

    /** Explicit setup operation; construction and read-only access checks never create folders. */
    public function provisionManagedFolders(): void
    {
        foreach ($this->managedFolders as $alias => $folder) {
            try { $exists = $this->transport->folderExists($folder); }
            catch (\Throwable $error) { throw new RuntimeException(sprintf('Unable to check managed folder "%s" for alias "%s".', $folder, $alias), 0, $error); }
            if ($exists) { continue; }
            try { $this->transport->createFolder($folder); }
            catch (\Throwable $error) { throw new RuntimeException(sprintf('Unable to create managed folder "%s" for alias "%s".', $folder, $alias), 0, $error); }
        }
    }

    public function listNew(?string $after = null, int $limit = 50): EmailBatch
    {
        if ($limit < 1 || $limit > 500) { throw new InvalidArgumentException('Limit must be 1–500.'); }
        $cursor = $after === null ? null : Reference::decode($after, $this->account, true);
        if ($cursor !== null && $cursor->folder !== $this->incomingFolder) { throw new InvalidArgumentException('Cursor belongs to another folder.'); }
        $status = $this->transport->select($this->incomingFolder);
        if ($cursor !== null && $cursor->validity !== (int)$status['uidvalidity']) { throw new RuntimeException('Stale UIDVALIDITY: explicit resynchronization required.'); }
        $last = $cursor?->uid ?? 0; $emails = [];
        $ids = array_values(array_filter($this->transport->search(['after'=>$last]), static fn(int $uid): bool => $uid > $last));
        sort($ids, SORT_NUMERIC);
        foreach (array_slice($ids,0,$limit) as $uid) {
            $reference = new Reference($this->account,$this->incomingFolder,(int)$status['uidvalidity'],$uid);
            $emails[] = $this->get($reference->encode()); $last = $uid;
        }
        return new EmailBatch($emails,(new Reference($this->account,$this->incomingFolder,(int)$status['uidvalidity'],$last))->encode());
    }

    /**
     * Observe one folder without changing flags, even in automatic mode.
     * A null cursor reports all existing messages as added, in batches.
     * Persist nextCursor only after processing the complete result.
     */
    public function syncFolder(string $folder, ?string $cursor = null, int $limit = 50): FolderChanges
    {
        Headers::validate($folder);
        if ($folder === '' || $limit < 1 || $limit > 500) { throw new InvalidArgumentException('Provide a nonempty folder and a limit of 1–500.'); }
        if (strcasecmp($folder, 'INBOX') === 0) { $folder = 'INBOX'; }
        $previous = $cursor === null ? null : SyncCursor::decode($cursor, $this->account, $folder);
        if (!$this->transport instanceof SyncTransport) { throw new RuntimeException('Transport does not support folder synchronization.'); }
        $status = $this->transport->select($folder);
        $validity = (int)$status['uidvalidity'];
        if ($previous !== null && $previous->validity !== $validity) { throw new SyncResetRequired($folder); }
        $uids = $this->transport->search([]);
        if (count($uids) > SyncCursor::MAX_MESSAGES) { throw new RuntimeException('Folder synchronization supports at most 10000 messages per folder.'); }
        $current = [];
        foreach (array_chunk($uids, 100) as $chunk) {
            foreach ($this->transport->syncFlags($chunk) as $uid => $flags) {
                if (!is_int($uid) || !in_array($uid, $chunk, true)) { throw new RuntimeException('Unexpected UID in synchronization response.'); }
                $current[$uid] = SyncCursor::flags($flags);
            }
        }
        ksort($current, SORT_NUMERIC);
        $known = $previous?->flags ?? [];
        $events = [];
        foreach (array_diff_key($known, $current) as $uid => $_) { $events[] = ['removed', $uid]; }
        foreach ($current as $uid => $flags) {
            if (!array_key_exists($uid, $known)) { $events[] = ['added', $uid]; }
            elseif (!SyncCursor::sameFlags($known[$uid], $flags)) { $events[] = ['flags', $uid]; }
        }
        $added = []; $changed = []; $removed = [];
        foreach (array_slice($events, 0, $limit) as [$kind, $uid]) {
            $id = (new Reference($this->account, $folder, $validity,$uid))->encode();
            if ($kind === 'removed') { $removed[] = $id; unset($known[$uid]); }
            elseif ($kind === 'flags') {
                $changed[] = new FlagChange($id, $known[$uid], $current[$uid]);
                $known[$uid] = $current[$uid];
            } else {
                $email = $this->read($id);
                $known[$uid] = SyncCursor::flags($email->flags());
                $added[] = $email;
            }
        }
        $finalStatus = $this->transport->select($folder);
        if ((int)$finalStatus['uidvalidity'] !== $validity) { throw new SyncResetRequired($folder); }
        return new FolderChanges(
            folder: $folder, added: $added, flagsChanged: $changed, removed: $removed,
            nextCursor: (new SyncCursor($this->account,$folder,$validity,$known))->encode(),
            hasMore: count($events) > $limit, isInitialSync: $previous === null,
        );
    }

    public function get(string $id): Email
    {
        $email = $this->read($id);
        return $this->isAutomatic('seen') && !in_array('\\Seen',$email->flags(),true) ? $this->markRead($email) : $email;
    }

    /** Read one message without automatic flag changes. */
    public function peek(string $id): Email { return $this->read($id); }

    private function read(string $id): Email
    {
        [$ref, $meta, $headers] = $this->loadHeaders($id, 1048576);
        $parts = Mime::leaves($meta['BODYSTRUCTURE'] ?? []);
        $attachments = $this->attachmentsFor($id, $parts);
        $loaded = null;
        $body = Body::lazy(function () use ($ref, $parts, &$loaded): Body {
            if ($loaded !== null) {
                return $loaded;
            }
            $this->selectReference($ref);
            $text = null;
            $html = null;
            $budget = self::MAX_BYTES;
            foreach ($parts as $part) {
                if ($part['attachment'] || !in_array($part['type'], ['text/plain', 'text/html'], true)) {
                    continue;
                }
                if ($part['size'] > $budget) {
                    throw new RuntimeException('Message body exceeds byte limit.');
                }
                $raw = $this->transport->part($ref->uid, $part['part'], $budget);
                $budget -= strlen($raw);
                $decoded = Mime::decode($raw, $part['encoding'], $part['charset']);
                if ($part['type'] === 'text/plain') {
                    $text = ($text ?? '') . $decoded;
                } else {
                    $html = ($html ?? '') . $decoded;
                }
            }
            return $loaded = new Body($text, $html);
        });
        return Email::received($headers, $body, $attachments, $id, $meta['FLAGS'] ?? []);
    }

    /**
     * Read headers, flags and attachment descriptors without fetching body content or setting Seen.
     *
     * maxReadBytes bounds charged header/structure bytes; an oversized header is an explicit error.
     * IDs identify mailbox locations and are not authorization tokens.
     *
     * @return array<string,mixed> Scalar metadata; addresses are lists, attachment id is the MIME section.
     * @throws RuntimeException For missing messages, stale UIDVALIDITY or exhausted byte budgets.
     * @example $metadata = $client->inspect($id); // $metadata['from'], $metadata['attachments']
     * @see self::readBody()
     */
    public function inspect(string $id, int $maxReadBytes = 262144): array
    {
        [$ref, $meta, $headers, $used] = $this->loadHeaders($id, $maxReadBytes);
        $parts = Mime::leaves($meta['BODYSTRUCTURE'] ?? []);
        $email = Email::received($headers, new Body(), $this->attachmentsFor($id, $parts), $id, $meta['FLAGS'] ?? []);
        $addresses = static fn (array $items): array => array_map(
            static fn (EmailAddress $address): string => $address->getAddress(), $items,
        );
        return [
            'id' => $id,
            'accountId' => $this->account,
            'folder' => $ref->folder,
            'subject' => $email->subject(),
            'from' => $addresses($email->from()),
            'to' => $addresses($email->to()),
            'cc' => $addresses($email->cc()),
            'bcc' => $addresses($email->bcc()),
            'replyTo' => $addresses($email->replyTo()),
            'sender' => $email->sender()?->getAddress(),
            'messageId' => $email->messageId(),
            'inReplyTo' => $email->inReplyTo(),
            'references' => $email->references(),
            'date' => $email->date()?->format(DATE_ATOM),
            'flags' => $email->flags(),
            'size' => (int) ($meta['RFC822.SIZE'] ?? 0),
            'attachments' => array_map(static fn (Attachment $attachment): array => [
                'id' => $attachment->part,
                'filename' => $attachment->filename(),
                'mediaType' => $attachment->mediaType(),
                'size' => $attachment->size,
            ], $email->attachments()),
            'bytesRead' => $used,
        ];
    }

    private function loadHeaders(string $id, int $maxReadBytes): array
    {
        if ($maxReadBytes < 64 || $maxReadBytes > 25000000) {
            throw new InvalidArgumentException('Header read budget must be 64–25000000 bytes.');
        }
        $ref = Reference::decode($id, $this->account);
        $this->selectReference($ref);
        $meta = $this->transport->metadata($ref->uid);
        if (($meta['UID'] ?? 0) != $ref->uid) {
            throw new RuntimeException('Message no longer exists: ' . $id);
        }
        $used = strlen(json_encode($meta, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        if ($used >= $maxReadBytes) {
            throw new RuntimeException('Message structure exceeds header read budget: ' . $id);
        }
        $raw = $this->transport->part($ref->uid, 'HEADER', min(256000, $maxReadBytes - $used));
        return [$ref, $meta, Headers::parse($raw), $used + strlen($raw)];
    }

    private function attachmentsFor(string $id, array $parts): array
    {
        $attachments = [];
        foreach ($parts as $part) {
            if ($part['attachment'] || !in_array($part['type'], ['text/plain', 'text/html'], true)) {
                $attachments[] = Attachment::remote(
                    $part['filename'] ?? 'attachment', $part['type'], $part['size'],
                    $id, $part['part'], $part['encoding'], $part['cid'],
                );
            }
        }
        return $attachments;
    }

    /**
     * Search newest UIDs first, inspecting headers only.
     *
     * Address fields from/to/cc/bcc/recipients/participants use OR within a field, AND across fields.
     * since/before use IMAP internal dates; subject is a substring; messageId/inReplyTo are exact.
     * scope adds another AND group, allowing a fixed application policy plus model-supplied criteria.
     * A page may be empty while hasMore is true: continue its cursor to scan older UID windows.
     * The cursor is transient and bound to this client, folder, normalized query and UIDVALIDITY.
     *
     * @return array{messages:array,hasMore:bool,nextCursor:?string,bytesRead:int,stopReason:string}
     * @example $page = $client->search('INBOX', ['participants' => ['contact@example.org']]);
     * @throws RuntimeException For expired cursors, stale folders or header budget errors.
     * @see self::inspect()
     */
    public function search(
        string $folder,
        array $query = [],
        ?string $cursor = null,
        int $limit = 20,
        int $maxReadBytes = 262144,
    ): array {
        Headers::validate($folder);
        if ($folder === '' || $limit < 1 || $limit > 100 || $maxReadBytes < 1024 || $maxReadBytes > 25000000) {
            throw new InvalidArgumentException('Search requires folder, limit 1–100 and byte budget 1024–25000000.');
        }
        $folder = strcasecmp($folder, 'INBOX') === 0 ? 'INBOX' : $folder;
        $query = SearchQuery::normalize($query);
        $key = hash('sha256', json_encode([$folder, $query], JSON_THROW_ON_ERROR));
        $state = $cursor === null ? null : $this->cursorState($cursor, 'search', $key);
        $status = $this->transport->select($folder);
        $validity = (int) $status['uidvalidity'];
        if ($state !== null && $state['validity'] !== $validity) {
            throw new RuntimeException('Stale search UIDVALIDITY; restart mailbox search.');
        }
        if ($state !== null && isset($state['result'])) {
            if (count($state['result']['messages']) > $limit) {
                throw new InvalidArgumentException('Search cursor replay requires its original result limit.');
            }
            return array_replace($state['result'], ['bytesRead' => 0]);
        }
        if (!isset($status['uidnext']) || (int) $status['uidnext'] < 1) {
            throw new RuntimeException('Mailbox search requires UIDNEXT from EXAMINE: ' . $folder);
        }
        $upper = $state['upper'] ?? ((int) $status['uidnext'] - 1);
        $lower = max(1, $upper - min(256, intdiv($maxReadBytes, 16)) + 1);
        $messages = [];
        $used = 0;
        $reason = 'page';
        if ($upper >= 1) {
            $uids = $this->transport->search(['uidRange' => [$lower, $upper], 'query' => $query]);
            $uids = array_values(array_filter($uids, static fn (int $uid): bool => $uid >= $lower && $uid <= $upper));
            rsort($uids, SORT_NUMERIC);
            $used += strlen(implode(' ', $uids));
            $nextUpper = $lower - 1;
            foreach ($uids as $uid) {
                if (count($messages) >= $limit || $maxReadBytes - $used < 1024) {
                    $nextUpper = $uid;
                    $reason = $maxReadBytes - $used < 1024 ? 'read_budget' : 'page';
                    break;
                }
                $id = (new Reference($this->account, $folder, $validity, $uid))->encode();
                $message = $this->inspect($id, $maxReadBytes - $used);
                $used += $message['bytesRead'];
                if (SearchQuery::matches($message, $query)) {
                    $messages[] = $message;
                }
            }
        } else {
            $nextUpper = 0;
        }
        $this->selectReference(new Reference($this->account, $folder, $validity, 0));
        $more = $nextUpper >= 1;
        $next = $more ? $this->storeCursor([
            'kind' => 'search', 'key' => $key, 'validity' => $validity, 'upper' => $nextUpper,
        ]) : null;
        $result = ['messages' => $messages, 'hasMore' => $more, 'nextCursor' => $next,
            'bytesRead' => $used, 'stopReason' => $more ? $reason : 'end'];
        if ($cursor !== null && isset($this->pageCursors[$cursor])) {
            $this->pageCursors[$cursor]['result'] = $result;
        }
        return $result;
    }

    /**
     * Read a UTF-8 body window, preserving quotes, forwards and signatures.
     *
     * Plaintext is preferred; HTML-only messages use a streaming text view. Both the MIME decoder
     * and body position survive cursor continuation. No complete source body is fetched first.
     * maxBytes bounds content, not JSON wrapping; callers reserve their own metadata overhead.
     * A read_budget stop is resumable and never reports EOF. Hard decoder limits throw explicitly.
     *
     * @return array{content:string,hasMore:bool,nextCursor:?string,bytesRead:int,stopReason:string}
     * @example $page = $client->readBody($id); $next = $client->readBody($id, $page['nextCursor']);
     * @see self::inspect()
     */
    public function readBody(
        string $id,
        ?string $cursor = null,
        int $lineCount = 10,
        int $maxBytes = 8192,
        int $maxReadBytes = 262144,
    ): array {
        if (!$this->transport instanceof PagedTransport) {
            throw new RuntimeException('Transport does not support partial MIME reads.');
        }
        if ($lineCount < 1 || $lineCount > 1000 || $maxBytes < 4 || $maxBytes > 1048576
            || $maxReadBytes < 1024 || $maxReadBytes > 25000000) {
            throw new InvalidArgumentException('Invalid paginated body line or byte budget.');
        }
        $ref = Reference::decode($id, $this->account);
        $this->selectReference($ref);
        $state = $cursor === null ? null : $this->cursorState($cursor, 'body', $id);
        if ($state !== null && isset($state['result'])) {
            if (strlen($state['result']['content']) > $maxBytes
                || substr_count($state['result']['content'], "\n")
                    + (str_ends_with($state['result']['content'], "\n") || $state['result']['content'] === '' ? 0 : 1) > $lineCount) {
                throw new InvalidArgumentException('Body cursor replay requires its original output window.');
            }
            return array_replace($state['result'], ['bytesRead' => 0]);
        }
        $meta = $this->transport->metadata($ref->uid);
        if (($meta['UID'] ?? 0) != $ref->uid) {
            throw new RuntimeException('Message no longer exists: ' . $id);
        }
        $structure = json_encode($meta['BODYSTRUCTURE'] ?? [], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $fingerprint = hash('sha256', $structure);
        $used = strlen(json_encode($meta, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        if ($used + 16 >= $maxReadBytes) {
            throw new RuntimeException('Message structure exceeds body read budget: ' . $id);
        }
        if ($state !== null && $state['fingerprint'] !== $fingerprint) {
            throw new RuntimeException('MIME structure changed during paginated read: ' . $id);
        }
        if ($state === null) {
            $parts = array_values(array_filter(Mime::leaves($meta['BODYSTRUCTURE'] ?? []),
                static fn (array $part): bool => !$part['attachment'] && in_array($part['type'], ['text/plain', 'text/html'], true)));
            $plain = array_values(array_filter($parts, static fn (array $part): bool => $part['type'] === 'text/plain'));
            $parts = $plain ?: array_values(array_filter($parts, static fn (array $part): bool => $part['type'] === 'text/html'));
            $reader = new BodyReader($parts,
                fn (string $section, int $offset, int $length): string => $this->transport->readPart($ref->uid, $section, $offset, $length));
        } else {
            $reader = $state['reader'];
        }
        try {
            $page = $reader->page($lineCount, $maxBytes, $maxReadBytes - $used);
        } catch (\Throwable $error) {
            foreach ($this->pageCursors as $token => $entry) {
                if (($entry['reader'] ?? null) === $reader) {
                    unset($this->pageCursors[$token]);
                }
            }
            throw $error;
        }
        $page['bytesRead'] += $used;
        $page['nextCursor'] = $page['hasMore'] ? $this->storeCursor([
            'kind' => 'body', 'key' => $id, 'fingerprint' => $fingerprint, 'reader' => $reader,
        ]) : null;
        if ($cursor !== null && isset($this->pageCursors[$cursor])) {
            $this->pageCursors[$cursor]['result'] = $page;
        }
        return $page;
    }

    /**
     * Extract exactly one attachment, after the caller has authorized its parent message.
     *
     * maxBytes limits decoded bytes; maxReadBytes limits charged wire plus decoding bytes.
     * The caller owns and closes stream. No attachment data is returned in a JSON string.
     *
     * @return array{stream:resource,bytesRead:int}
     * @example $file = $client->downloadAttachment($id, $metadata['attachments'][0]['id']);
     * @see self::inspect()
     */
    public function downloadAttachment(
        string $id,
        string $attachmentId,
        int $maxBytes = 10000000,
        int $maxReadBytes = 40001024,
    ): array {
        if ($maxBytes < 1 || $maxBytes > self::MAX_BYTES || $maxReadBytes < 64 || $maxReadBytes > 100001024) {
            throw new InvalidArgumentException('Invalid attachment read budget.');
        }
        $ref = Reference::decode($id, $this->account);
        $this->selectReference($ref);
        $meta = $this->transport->metadata($ref->uid);
        if (($meta['UID'] ?? 0) != $ref->uid) {
            throw new RuntimeException('Attachment parent no longer exists: ' . $id);
        }
        $used = strlen(json_encode($meta, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        foreach ($this->attachmentsFor($id, Mime::leaves($meta['BODYSTRUCTURE'] ?? [])) as $attachment) {
            if ($attachment->part !== $attachmentId) {
                continue;
            }
            if ($attachment->size + $used >= $maxReadBytes || $attachment->size > $maxBytes * 4 + 1024) {
                throw new RuntimeException('Attachment exceeds wire read budget: ' . $attachmentId);
            }
            $raw = $this->transport->part($ref->uid, $attachmentId, min($maxReadBytes - $used, $maxBytes * 4 + 1024));
            $bytes = Mime::decode($raw, $attachment->encoding);
            $used += strlen($raw) + strlen($bytes);
            if (strlen($bytes) > $maxBytes || $used > $maxReadBytes) {
                throw new RuntimeException('Attachment exceeds decoded read budget: ' . $attachmentId);
            }
            $stream = fopen('php://temp/maxmemory:1048576', 'w+b');
            if ($stream === false || fwrite($stream, $bytes) !== strlen($bytes) || !rewind($stream)) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
                throw new RuntimeException('Cannot materialize selected attachment: ' . $attachmentId);
            }
            return ['stream' => $stream, 'bytesRead' => $used];
        }
        throw new InvalidArgumentException('Attachment does not belong to message: ' . $attachmentId);
    }

    /**
     * Check existing folders without creating folders, storing flags or appending probe messages.
     *
     * Servers without ACL support report unknown write rights (null), never assumed success.
     * @return array<string,array{read:bool,write:?bool,append:?bool,flags:?bool,reason:?string}>
     * @example $access = $client->checkAccess(['INBOX', 'Sent', 'Drafts']);
     * @see self::provisionManagedFolders()
     */
    public function checkAccess(array $folders): array
    {
        if (!$this->transport instanceof PagedTransport) {
            throw new RuntimeException('Transport does not support non-mutating access checks.');
        }
        $result = [];
        foreach ($folders as $folder) {
            if (!is_string($folder) || $folder === '') {
                throw new InvalidArgumentException('Access check requires nonempty folder names.');
            }
            Headers::validate($folder);
            $result[$folder] = $this->transport->checkAccess($folder);
        }
        return $result;
    }

    private function cursorState(string $cursor, string $kind, string $key): array
    {
        $state = $this->pageCursors[$cursor] ?? null;
        if ($state === null || $state['kind'] !== $kind || $state['key'] !== $key) {
            throw new InvalidArgumentException('Unknown, expired or mismatched mailbox cursor.');
        }
        return $state;
    }

    private function storeCursor(array $state): string
    {
        while (count($this->pageCursors) >= 128) {
            array_shift($this->pageCursors);
        }
        $cursor = bin2hex(random_bytes(16));
        $this->pageCursors[$cursor] = $state;
        return $cursor;
    }

    /** @return resource Caller owns and closes the returned stream. */
    public function openAttachment(Email $email, Attachment $attachment, int $maxBytes = 10_000_000)
    {
        if ($maxBytes < 1 || $maxBytes > self::MAX_BYTES) { throw new InvalidArgumentException('Invalid attachment byte limit.'); }
        if (!in_array($attachment,$email->attachments(),false)) { throw new InvalidArgumentException('Attachment does not belong to this Email.'); }
        $bytes = $this->attachmentBytes($attachment,$maxBytes);
        $stream = fopen('php://temp','w+b');
        if ($stream === false) { throw new RuntimeException('Cannot allocate attachment stream.'); }
        fwrite($stream,$bytes); rewind($stream); return $stream;
    }

    private function attachmentBytes(Attachment $attachment, int $maxBytes): string
    {
        if ($attachment->content !== null) { $bytes = $attachment->content; }
        else {
            $ref = Reference::decode($attachment->sourceId ?? '',$this->account); $this->selectReference($ref);
            $meta = $this->transport->metadata($ref->uid); $found = false;
            foreach (Mime::leaves($meta['BODYSTRUCTURE'] ?? []) as $part) {
                if ($part['part'] === $attachment->part && $part['size'] === $attachment->size && $part['encoding'] === $attachment->encoding && $part['type'] === $attachment->mediaType()) { $found = true; break; }
            }
            if (!$found) { throw new RuntimeException('Attachment descriptor is stale or invalid.'); }
            $wireLimit = $maxBytes * 4 + 1024;
            if ($attachment->size > $wireLimit) { throw new RuntimeException('Attachment exceeds byte limit.'); }
            $bytes = Mime::decode($this->transport->part($ref->uid,$attachment->part,$wireLimit),$attachment->encoding);
        }
        if (strlen($bytes) > $maxBytes) { throw new RuntimeException('Attachment exceeds byte limit.'); }
        return $bytes;
    }

    private function materialize(Email $email): array
    {
        $budget = self::MAX_BYTES; $files = [];
        foreach ($email->attachments() as $a) {
            $bytes = $this->attachmentBytes($a,$budget); $budget -= strlen($bytes);
            $files[] = Attachment::fromBytes($a->filename(),$a->mediaType(),$bytes,$a->contentId);
        }
        return $files;
    }

    public function saveDraft(Email $email): Email
    {
        $resolved = $email->resolve($this->from,$this->defaults);
        if ($resolved->id() !== null) { $this->selectReference(Reference::decode($resolved->id(),$this->account)); }
        $files = $this->materialize($resolved); $mime = Mime::build($resolved,$files);
        if (strlen($mime) > self::MAX_BYTES * 2) { throw new RuntimeException('Draft exceeds byte limit.'); }
        $fingerprint = Mime::fingerprint($resolved,$files);
        $find = function () use ($resolved): array {
            $status = $this->transport->select($this->draftsFolder);
            $matches = [];
            foreach ($this->transport->search(['messageId'=>$resolved->messageId()]) as $uid) {
                $existing = $this->read((new Reference($this->account,$this->draftsFolder,(int)$status['uidvalidity'],$uid))->encode());
                if ($existing->messageId() === $resolved->messageId()) { $matches[] = $existing; }
            }
            return $matches;
        };
        try {
            $matches = $find();
            if ($matches === []) {
                $this->transport->select($this->draftsFolder,true);
            }
        } catch (\Throwable $error) {
            throw new RuntimeException(
                sprintf('Unable to access configured drafts folder "%s" while saving draft.', $this->draftsFolder),
                0,
                $error
            );
        }
        if ($matches === []) {
            $this->transport->append($this->draftsFolder,$mime);
            try {
                $matches = $find();
            } catch (\Throwable $error) {
                throw new RuntimeException(
                    sprintf('Unable to access configured drafts folder "%s" while saving draft.', $this->draftsFolder),
                    0,
                    $error
                );
            }
        }
        if (count($matches) !== 1) { throw new RuntimeException('Draft identity is ambiguous or APPEND outcome is unknown; resynchronize.'); }
        $stored = $matches[0];
        if (Mime::fingerprint($stored,$this->materialize($stored)) !== $fingerprint) { throw new RuntimeException('Message-ID content conflict; existing draft was not overwritten.'); }
        return $resolved->onServer($stored->id(),$stored->flags());
    }

    public function reply(Email $email, string $markdown = '', EmailAddress|string|null $from = null, array $quote = [], Signature|false|null $signature = null, ?string $signaturePosition = null): Email
    { return $email->reply($this->author($from),$markdown,array_replace($this->defaults->quote,$quote),$signature ?? $this->defaults->signatures['reply'],$signaturePosition ?? $this->defaults->position); }

    public function replyAll(Email $email, string $markdown = '', array $exclude = [], EmailAddress|string|null $from = null, array $quote = [], Signature|false|null $signature = null, ?string $signaturePosition = null): Email
    { return $email->replyAll($this->author($from),$markdown,$exclude,array_replace($this->defaults->quote,$quote),$signature ?? $this->defaults->signatures['reply'],$signaturePosition ?? $this->defaults->position); }

    public function forward(Email $email, EmailAddress|string|array $to = [], string $markdown = '', bool $includeAttachments = false, EmailAddress|string|null $from = null, array $quote = [], Signature|false|null $signature = null, ?string $signaturePosition = null): Email
    { return $email->forward($this->author($from),$to,$markdown,$includeAttachments,array_replace($this->defaults->quote,$quote),$signature ?? $this->defaults->signatures['forward'],$signaturePosition ?? $this->defaults->position); }

    private function author(EmailAddress|string|null $from): EmailAddress|string
    { return $from ?? $this->from ?? throw new InvalidArgumentException('No configured or explicit From.'); }

    public function markRead(Email $email): Email { return $this->addFlag($email,'\\Seen'); }
    public function markUnread(Email $email): Email { return $this->removeFlag($email,'\\Seen'); }
    public function markAnswered(Email $email): Email { return $this->addFlag($email,'\\Answered'); }
    public function markForwarded(Email $email): Email { return $this->addFlag($email,'$Forwarded'); }
    public function addFlag(Email $email, string $flag): Email { return $this->changeFlag($email,$flag,true); }
    public function removeFlag(Email $email, string $flag): Email { return $this->changeFlag($email,$flag,false); }

    private function changeFlag(Email $email, string $flag, bool $add): Email
    {
        if (!in_array($flag,['\\Seen','\\Answered','\\Flagged'],true) && (!preg_match('/^[A-Za-z0-9$][A-Za-z0-9$_.-]{0,63}$/D',$flag))) { throw new InvalidArgumentException('Unsupported or protocol-controlled flag.'); }
        $ref = Reference::decode($email->id() ?? '',$this->account); $this->selectReference($ref,true);
        $this->transport->metadata($ref->uid); $this->transport->flag($ref->uid,$flag,$add);
        return $this->read($email->id());
    }

    public function moveTo(Email $email, string $folder, bool $createFolder = false): Email
    {
        Headers::validate($folder);
        if ($folder === '') { throw new InvalidArgumentException('Target folder must be nonempty.'); }
        if (strcasecmp($folder, 'INBOX') === 0) { $folder = 'INBOX'; }
        $ref = Reference::decode($email->id() ?? '',$this->account);
        $senders = array_map(static fn(EmailAddress $address): string => $address->getAddress(), $email->from());
        $context = sprintf(
            'source-folder="%s", target-folder="%s", message-id="%s", from="%s", date="%s", subject="%s"',
            $ref->folder,
            $folder,
            $email->messageId() ?? 'unknown',
            $senders === [] ? 'unknown' : implode(', ', $senders),
            $email->date()?->format(DATE_ATOM) ?? 'unknown',
            $email->subject(),
        );
        try {
            $targetExists = $this->transport->folderExists($folder);
        } catch (\Throwable $error) {
            throw new RuntimeException('Unable to check target folder before moving email: ' . $context . '. Cause: ' . $error->getMessage(), previous: $error);
        }
        if (!$targetExists && !$createFolder) {
            throw new RuntimeException('Cannot move email because target folder does not exist: ' . $context . '.');
        }
        if (!$targetExists) {
            try { $this->transport->createFolder($folder); }
            catch (\Throwable $error) {
                throw new RuntimeException('Unable to create target folder before moving email: ' . $context . '. Cause: ' . $error->getMessage(), previous: $error);
            }
        }
        try {
            $this->transport->select($folder);
            $this->selectReference($ref,true); $this->transport->metadata($ref->uid);
            if ($ref->folder === $folder) { return $this->read($email->id()); }
            [$validity,$uid] = $this->transport->move($ref->uid,$folder);
            return $this->read((new Reference($this->account,$folder,$validity,$uid))->encode());
        } catch (\Throwable $error) {
            throw new RuntimeException('Failed to move email via IMAP: ' . $context . '. Cause: ' . $error->getMessage(), previous: $error);
        }
    }

    public function moveToTrash(Email $email): Email
    { return $this->moveTo($email, $this->trashFolder); }

    private function selectReference(Reference $ref, bool $write = false): void
    {
        $status = $this->transport->select($ref->folder,$write);
        if ((int)$status['uidvalidity'] !== $ref->validity) { throw new RuntimeException('Stale UIDVALIDITY: explicit resynchronization required.'); }
    }
}
