<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Skills\Remote;

use RuntimeException;
use Throwable;

/**
 * Typed exception for remote-source extraction failures.
 *
 * `$reason` is one of the public constants — callers (the cache layer)
 * branch on it to surface the failure as `malformed` source state and
 * skip + warn.
 *
 * @internal
 */
final class RemoteExtractException extends RuntimeException
{
    public const string MALFORMED = 'malformed';

    public const string PATH_TRAVERSAL = 'path-traversal';

    public const string ABSOLUTE_PATH = 'absolute-path';

    public const string SYMLINK = 'symlink';

    public const string SIZE_LIMIT = 'size-limit';

    public const string ENTRY_COUNT = 'entry-count';

    public const string DISK_FULL = 'disk-full';

    public function __construct(
        string $message,
        public readonly string $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
