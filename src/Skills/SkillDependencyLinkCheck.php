<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Skills;

use SanderMuller\BoostCore\Conventions\Diagnostic;

/**
 * Warns when a shipped skill links into a file of a `boost-requires`
 * dependency that the shipped copy of that dependency does not have.
 *
 * A dependency binds to a name, not a provider
 * (`internal/specs/skill-dependencies.md` §4.1): a host `.ai/skills/<name>`
 * copy satisfies a vendor skill's demand for `<name>`. Emission writes only
 * the shipped copy's own assets, so a dependent that links to
 * `../<name>/references/x.md` gets a dead link when the satisfying copy has
 * no `references/x.md`. When the vendor copy of `<name>` was tag-dropped,
 * no host-shadow note fires either, so this check is the only signal.
 *
 * Scans the dependent's body and its `.md` assets. Each link resolves
 * relative to the file that holds it, so `../scripts/x` in
 * `references/a.md` stays inside the dependent and is not checked. Only
 * links into a required, shipped dependency are checked: an unshipped
 * dependency already gets a resolver warning. A path stops at Markdown
 * emphasis, a table pipe or a glob character, so `scripts/*.mjs` is checked
 * as the directory `scripts/`.
 *
 * @internal
 */
final class SkillDependencyLinkCheck
{
    private const string LINK_PATTERN = '~(?<![\w./-])((?:\.\./)+)([a-z0-9][a-z0-9-]*)/([^\s()\[\]`"\'<>#?*|{}]*)~';

    /**
     * @param  list<Skill>  $skills  Post-rescue shipped set.
     * @return list<Diagnostic>  One warning per dependent and dependency pair with dead links.
     */
    public static function diagnostics(array $skills): array
    {
        /** @var array<string, Skill> $byName */
        $byName = [];
        foreach ($skills as $skill) {
            $byName[$skill->name] = $skill;
        }

        $diagnostics = [];
        foreach ($skills as $skill) {
            foreach (self::deadLinksByDependency($skill, $byName) as $depName => $paths) {
                $diagnostics[] = Diagnostic::warning(null, sprintf(
                    'skill `%s` requires `%s` and links to files that the shipped `%s` (%s) does not have: %s. These links are dead after sync. Add the files to that copy, or exclude `%s`.',
                    $skill->name,
                    $depName,
                    $depName,
                    self::describeSource($byName[$depName]),
                    implode(', ', array_map(static fn (string $path): string => '`' . $path . '`', $paths)),
                    $skill->name,
                ));
            }
        }

        return $diagnostics;
    }

    /**
     * @param  array<string, Skill>  $byName
     * @return array<string, list<string>>  Dependency name → missing paths, in first-seen order.
     */
    private static function deadLinksByDependency(Skill $skill, array $byName): array
    {
        $dead = [];
        foreach (self::markdownFiles($skill) as $fileDepth => $contents) {
            foreach (self::crossSkillLinks($contents, $fileDepth) as [$depName, $path]) {
                if ($depName === $skill->name || ! in_array($depName, $skill->requires, true)) {
                    continue;
                }

                $dep = $byName[$depName] ?? null;
                if (! $dep instanceof Skill || self::hasPath($dep, $path)) {
                    continue;
                }

                $dead[$depName] ??= [];
                if (! in_array($path, $dead[$depName], true)) {
                    $dead[$depName][] = $path;
                }
            }
        }

        return $dead;
    }

    /**
     * @return iterable<int, string>  Directory depth of the file inside the skill dir → contents.
     */
    private static function markdownFiles(Skill $skill): iterable
    {
        yield 0 => $skill->body;

        foreach ($skill->assets as $asset) {
            if (str_ends_with(strtolower($asset->relativePath), '.md')) {
                yield substr_count($asset->relativePath, '/') => $asset->contents;
            }
        }
    }

    /**
     * A link leaves the skill dir when it climbs one level more than the
     * file's own depth; the next segment then names the target skill.
     *
     * @return list<array{0: string, 1: string}>  [skill name, path inside that skill]
     */
    private static function crossSkillLinks(string $contents, int $fileDepth): array
    {
        if (preg_match_all(self::LINK_PATTERN, $contents, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        $links = [];
        foreach ($matches as $match) {
            if (substr_count($match[1], '../') !== $fileDepth + 1) {
                continue;
            }

            $links[] = [$match[2], rtrim($match[3], '.,;:')];
        }

        return $links;
    }

    private static function hasPath(Skill $dep, string $path): bool
    {
        if ($path === '' || $path === 'SKILL.md') {
            return true;
        }

        $directory = rtrim($path, '/') . '/';
        foreach ($dep->assets as $asset) {
            if ($asset->relativePath === $path || str_starts_with($asset->relativePath, $directory)) {
                return true;
            }
        }

        return false;
    }

    private static function describeSource(Skill $dep): string
    {
        return $dep->isHostAuthored()
            ? 'the host copy in `.ai/skills/`'
            : sprintf('the copy from `%s`', $dep->sourceVendor);
    }
}
