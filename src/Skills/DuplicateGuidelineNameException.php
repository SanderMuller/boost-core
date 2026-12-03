<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Skills;

use RuntimeException;

/**
 * ONE package ships two guidelines with the same name, for example
 * `guidelines/core.md` and `guidelines/v4/core.md`. Separate from
 * {@see CollidingSkillsException}, whose message would name the same package
 * twice.
 *
 * @internal
 */
final class DuplicateGuidelineNameException extends RuntimeException
{
    /**
     * @param  list<string>  $paths  The two source files claiming the name.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $vendor,
        public readonly array $paths,
    ) {
        parent::__construct(sprintf(
            'Package %s ships two guidelines named "%s" (%s). Rename one file or give it a distinct `name` frontmatter, or run with --force to keep the first.',
            $vendor,
            $name,
            implode(' and ', $paths),
        ));
    }
}
