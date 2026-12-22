<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Conventions;

/**
 * The per-developer conventions layers as read from disk, before schema
 * filtering: the user file, then `boost.local.json` (higher precedence). They
 * apply only to gitignored skill output; see {@see EffectiveConventions}.
 *
 * @internal
 */
final readonly class LocalConventions
{
    public const string USER_LABEL = 'user conventions file';

    /**
     * @param  array<string, mixed>  $user  decoded user-file values ([] when the file is absent, unusable or the layer is disabled)
     * @param  array<string, mixed>  $projectLocal  decoded `boost.local.json` values (same rule)
     * @param  ?string  $userFile  absolute path of the user file when it loaded
     * @param  ?string  $projectLocalFile  absolute path of `boost.local.json` when it loaded
     * @param  list<Diagnostic>  $diagnostics  load-time warnings
     */
    public function __construct(
        public array $user = [],
        public array $projectLocal = [],
        public ?string $userFile = null,
        public ?string $projectLocalFile = null,
        public array $diagnostics = [],
    ) {}

    public static function none(): self
    {
        return new self();
    }

    /**
     * True when neither layer carries a value. Diagnostics do not count: a
     * broken file yields an empty layer plus a warning.
     */
    public function isEmpty(): bool
    {
        return $this->user === [] && $this->projectLocal === [];
    }

    /**
     * @return list<string>
     */
    public function loadedFiles(): array
    {
        return array_values(array_filter([$this->userFile, $this->projectLocalFile], static fn (?string $file): bool => $file !== null));
    }
}
