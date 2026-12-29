<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Tests\Doubles;

use SanderMuller\BoostCore\Conventions\Diagnostic;
use SanderMuller\BoostCore\Sync\InstalledPackages;
use SanderMuller\BoostCore\Sync\PackageInfo;
use SanderMuller\BoostCore\Sync\SyncEngine;
use SanderMuller\BoostCore\Sync\SyncResult;

/**
 * Sets `XDG_CONFIG_HOME` and clears `BOOST_SKIP_GITIGNORE`; `__destruct`
 * restores both and deletes the tree, so a test needs no `afterEach`.
 */
final readonly class LocalConventionsSandbox
{
    private string $base;

    public string $root;

    private string $vendor;

    public string $xdg;

    private string|false $xdgBackup;

    private string|false $skipGitignoreBackup;

    public function __construct()
    {
        $this->base = sys_get_temp_dir() . '/boost-localconv-' . bin2hex(random_bytes(6));
        $this->root = $this->base . '/project';
        $this->vendor = $this->base . '/vendor-acme';
        $this->xdg = $this->base . '/xdg';
        mkdir($this->root . '/.ai/skills/check', 0o755, true);
        mkdir($this->root . '/.ai/guidelines', 0o755, true);
        mkdir($this->vendor . '/resources/boost', 0o755, true);
        mkdir($this->xdg . '/boost', 0o755, true);

        $this->xdgBackup = getenv('XDG_CONFIG_HOME');
        $this->skipGitignoreBackup = getenv('BOOST_SKIP_GITIGNORE');
        putenv('XDG_CONFIG_HOME=' . $this->xdg);
        putenv('BOOST_SKIP_GITIGNORE');

        file_put_contents($this->vendor . '/composer.json', json_encode(['name' => 'acme/conv'], JSON_THROW_ON_ERROR));
        file_put_contents($this->vendor . '/resources/boost/conventions-schema.json', json_encode([
            'type' => 'object',
            'properties' => [
                'local' => [
                    'type' => 'object',
                    'local' => true,
                    'properties' => [
                        'server' => ['type' => 'string', 'default' => 'generic'],
                        'port' => ['type' => 'integer'],
                        // Untyped: any value validates, so only the render can reject it.
                        'opts' => ['description' => 'any value'],
                    ],
                ],
                'jira' => ['type' => 'object', 'properties' => ['project_key' => ['type' => 'string']]],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->writeSkill("Server: <!--boost:conv path=\"local.server\" mode=\"inline\"-->.\nKey: <!--boost:conv path=\"jira.project_key\" mode=\"inline\" fallback=\"none\"-->.\n");
        file_put_contents($this->root . '/.ai/guidelines/rules.md', "# Rules\n\nGuideline server: <!--boost:conv path=\"local.server\" mode=\"inline\"-->.\n");
        $this->writeBoostPhp();
    }

    public function __destruct()
    {
        putenv($this->xdgBackup === false ? 'XDG_CONFIG_HOME' : 'XDG_CONFIG_HOME=' . $this->xdgBackup);
        putenv($this->skipGitignoreBackup === false ? 'BOOST_SKIP_GITIGNORE' : 'BOOST_SKIP_GITIGNORE=' . $this->skipGitignoreBackup);
        cleanupTestDir($this->base);
    }

    public function writeSkill(string $body): void
    {
        file_put_contents($this->root . '/.ai/skills/check/SKILL.md', "---\nname: check\ndescription: Check the app.\n---\n" . $body);
    }

    /**
     * @param  string  $frontmatter  extra frontmatter lines, each ending in a newline
     */
    public function writeSubagent(string $body, string $frontmatter = ''): void
    {
        if (! is_dir($this->root . '/.ai/subagents')) {
            mkdir($this->root . '/.ai/subagents', 0o755, true);
        }

        file_put_contents($this->root . '/.ai/subagents/reviewer.md', "---\nname: reviewer\ndescription: Reviews.\n{$frontmatter}---\n" . $body);
    }

    /**
     * @param  string  $dir  '' for the project root, or a sub-directory such as `.config`
     */
    public function writeBoostPhp(string $conventions = "['jira' => ['project_key' => 'ABC']]", string $extra = '', string $dir = ''): void
    {
        if ($dir !== '' && ! is_dir($this->root . '/' . $dir)) {
            mkdir($this->root . '/' . $dir, 0o755, true);
        }

        file_put_contents(
            $this->root . ($dir === '' ? '' : '/' . $dir) . '/boost.php',
            "<?php\n\ndeclare(strict_types=1);\n\nuse SanderMuller\\BoostCore\\Config\\BoostConfig;\nuse SanderMuller\\BoostCore\\Enums\\Agent;\n\nreturn BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withAllowedVendors(['acme/conv'])->withConventions({$conventions}){$extra};\n",
        );
    }

    public function moveBoostPhpTo(string $dir): void
    {
        unlink($this->root . '/boost.php');
        $this->writeBoostPhp(dir: $dir);
    }

    public function writeLocal(string $json, string $dir = ''): string
    {
        $path = $this->root . ($dir === '' ? '' : '/' . $dir) . '/boost.local.json';
        file_put_contents($path, $json);

        return $path;
    }

    public function writeUser(string $json): string
    {
        $path = $this->xdg . '/boost/conventions.json';
        file_put_contents($path, $json);

        return $path;
    }

    public function packages(): InstalledPackages
    {
        return new InstalledPackages(['acme/conv' => new PackageInfo('acme/conv', '1.0.0', $this->vendor)]);
    }

    public function sync(bool $check = false): SyncResult
    {
        return SyncEngine::default($this->packages())->sync($this->root, checkOnly: $check);
    }

    public function skill(): string
    {
        return (string) file_get_contents($this->root . '/.claude/skills/check/SKILL.md');
    }

    public function subagent(): string
    {
        return (string) file_get_contents($this->root . '/.claude/agents/boost/host/reviewer.md');
    }

    public function guidance(): string
    {
        return (string) file_get_contents($this->root . '/AGENTS.md');
    }

    public function gitignore(): string
    {
        return (string) file_get_contents($this->root . '/.gitignore');
    }

    public static function warnings(SyncResult $result): string
    {
        $lines = [];
        foreach ($result->diagnostics as $diagnostic) {
            if ($diagnostic->level === Diagnostic::LEVEL_WARNING) {
                $lines[] = ($diagnostic->slot ?? '') . ' | ' . $diagnostic->message;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<Diagnostic>
     */
    public static function errors(SyncResult $result): array
    {
        return array_values(array_filter($result->diagnostics, static fn (Diagnostic $d): bool => $d->isError()));
    }

    /**
     * @return list<string>
     */
    public static function trackedWrites(SyncResult $result): array
    {
        $out = [];
        foreach ($result->writes as $write) {
            if (! str_starts_with($write->relativePath, '.claude/skills/')) {
                $out[] = $write->relativePath . ' ' . $write->action->value;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public static function writesEndingWith(SyncResult $result, string $suffix): array
    {
        $out = [];
        foreach ($result->writes as $write) {
            if (str_ends_with($write->relativePath, $suffix)) {
                $out[] = $write->relativePath . ' ' . $write->action->value;
            }
        }

        return $out;
    }
}
