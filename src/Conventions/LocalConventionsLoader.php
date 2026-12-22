<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Conventions;

use JsonException;
use SanderMuller\BoostCore\Config\AmbiguousBoostConfigException;
use SanderMuller\BoostCore\Config\BoostConfig;
use SanderMuller\BoostCore\Config\BoostConfigPath;
use SanderMuller\BoostCore\Env;
use stdClass;

/**
 * Reads the two per-developer conventions files into a {@see LocalConventions}.
 *
 * JSON only, on purpose: no code runs on load, so every failure is catchable and
 * a broken file can never abort `composer install` through `BoostAutoSync`. A
 * file that cannot be read, is not valid JSON, or whose top level is not an
 * object yields one warning and an empty layer. Sync continues.
 *
 * @internal
 */
final readonly class LocalConventionsLoader
{
    public const string PROJECT_FILE = 'boost.local.json';

    public const string USER_FILE = 'boost/conventions.json';

    /**
     * @param  string  $configPath  absolute path of the resolved `boost.php`; `boost.local.json` is read from its directory
     */
    public function load(string $configPath): LocalConventions
    {
        /** @var list<Diagnostic> $diagnostics */
        $diagnostics = [];

        $userPath = self::userFilePath();
        $user = $userPath !== null ? $this->read($userPath, LocalConventions::USER_LABEL, $diagnostics) : null;

        $projectPath = self::projectFilePath($configPath);
        $project = $this->read($projectPath, self::PROJECT_FILE, $diagnostics);

        return new LocalConventions(
            user: $user ?? [],
            projectLocal: $project ?? [],
            userFile: $user !== null ? $userPath : null,
            projectLocalFile: $project !== null ? $projectPath : null,
            diagnostics: $diagnostics,
        );
    }

    /**
     * The layer as sync applies it: `boost.local.json` next to the resolved
     * config, plus the gitignore rule of {@see loadFor()}.
     */
    public function forProject(string $projectRoot, ?string $configFile, BoostConfig $config): LocalConventions
    {
        try {
            $configPath = BoostConfigPath::resolve(rtrim($projectRoot, '/'), $configFile)->path;
        } catch (AmbiguousBoostConfigException) {
            return LocalConventions::none();
        }

        return $this->loadFor($configPath, $config->manageGitignore && getenv(Env::SKIP_GITIGNORE) === false);
    }

    /**
     * {@see load()}, then drop the values when boost does not manage .gitignore:
     * the skill directories may then be tracked, so a local value could land in
     * a committed file. The layer is dropped with one warning instead.
     */
    public function loadFor(string $configPath, bool $gitignoreManaged): LocalConventions
    {
        $local = $this->load($configPath);
        if ($gitignoreManaged || $local->isEmpty()) {
            return $local;
        }

        return new LocalConventions(diagnostics: [...$local->diagnostics, Diagnostic::warning(null, sprintf(
            'per-developer conventions (%s) are ignored: boost does not manage .gitignore here (withGitignoreManagement(false) or %s), so the skill directories may be tracked and a local value could land in a committed file',
            implode(', ', $local->loadedFiles()),
            Env::SKIP_GITIGNORE,
        ))]);
    }

    /**
     * The anchored `.gitignore` pattern for `boost.local.json` next to the
     * resolved `boost.php` (`/boost.local.json`, `/.config/boost.local.json`),
     * or null when that config lives outside the project root.
     */
    public static function ignorePattern(string $projectRoot, string $configPath): ?string
    {
        $local = self::projectFilePath($configPath);
        $prefix = rtrim($projectRoot, '/') . '/';

        return str_starts_with($local, $prefix) ? '/' . substr($local, strlen($prefix)) : null;
    }

    /**
     * The `boost.local.json` line(s) to add to the managed `.gitignore` block.
     *
     * Listed ALWAYS (not only when the file exists), or the line would flip in
     * and out of the tracked `.gitignore` between developers who have one and
     * those who do not. Only when boost already manages agent paths, so a
     * project with no agents gets no `.gitignore` block for this file alone.
     *
     * @param  list<string>  $agentPatterns
     * @return list<string>
     */
    public static function managedIgnoreLines(array $agentPatterns, ?string $pattern): array
    {
        return ($agentPatterns !== [] && $pattern !== null) ? [$pattern] : [];
    }

    private static function projectFilePath(string $configPath): string
    {
        return rtrim(dirname($configPath), '/') . '/' . self::PROJECT_FILE;
    }

    /**
     * A relative `XDG_CONFIG_HOME` is ignored, as the XDG spec requires: it would
     * resolve against the working directory, so a file inside a repository
     * could act as the user file.
     */
    public static function userFilePath(): ?string
    {
        $xdg = getenv('XDG_CONFIG_HOME');
        if (is_string($xdg) && (str_starts_with($xdg, '/') || preg_match('#^[A-Za-z]:[\\/]#', $xdg) === 1)) {
            return rtrim($xdg, '/') . '/' . self::USER_FILE;
        }

        $home = getenv('HOME');
        if (is_string($home) && $home !== '') {
            return rtrim($home, '/') . '/.config/' . self::USER_FILE;
        }

        $userProfile = getenv('USERPROFILE');
        if (is_string($userProfile) && $userProfile !== '') {
            return rtrim($userProfile, '/\\') . '/.config/' . self::USER_FILE;
        }

        return null;
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     * @return array<string, mixed>|null
     */
    private function read(string $path, string $label, array &$diagnostics): ?array
    {
        if (! is_file($path)) {
            if (file_exists($path) || is_link($path)) {
                $diagnostics[] = Diagnostic::warning(null, sprintf('%s at %s is not a regular file — its values are ignored', $label, $path));
            }

            return null;
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            $diagnostics[] = Diagnostic::warning(null, sprintf('%s at %s could not be read — its values are ignored', $label, $path));

            return null;
        }

        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            $diagnostics[] = Diagnostic::warning(null, sprintf('%s at %s is not valid JSON (%s) — its values are ignored', $label, $path, $jsonException->getMessage()));

            return null;
        }

        if (! $decoded instanceof stdClass) {
            $diagnostics[] = Diagnostic::warning(null, sprintf('%s at %s must hold a JSON object at the top level — its values are ignored', $label, $path));

            return null;
        }

        $values = LocalConventionsMerger::fromJson($decoded);

        if (array_key_exists('schema-version', $values)) {
            unset($values['schema-version']);
            $diagnostics[] = Diagnostic::warning('schema-version', sprintf('%s at %s sets `schema-version` — ignored; the schema version is a project setting in boost.php', $label, $path));
        }

        return $values;
    }
}
