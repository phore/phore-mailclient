<?php
declare(strict_types=1);

namespace Phore\MailClient\Internal;

/** @internal Partial MIME reads and non-mutating capability checks. */
interface PagedTransport extends Transport
{
    /** Return at most length wire bytes starting at offset, without setting Seen. */
    public function readPart(int $uid, string $section, int $offset, int $length): string;

    /** @return array{read:bool,write:?bool,append:?bool,flags:?bool,reason:?string} */
    public function checkAccess(string $folder): array;
}
