<?php declare(strict_types=1);

use Composer\Console\Application as ComposerApplication;
use SanderMuller\BoostCore\Commands\DoctorCommand;
use SanderMuller\BoostCore\Commands\SyncCommand;
use SanderMuller\BoostCore\Commands\WrapperEntryPointReporter;
use SanderMuller\BoostCore\Config\BoostConfig;
use SanderMuller\BoostCore\Discovery\PackagistVersionLookup;
use SanderMuller\BoostCore\Skills\Remote\HttpResponse;
use SanderMuller\BoostCore\Sync\EmitterAction;
use SanderMuller\BoostCore\Sync\EmitterResult;
use SanderMuller\BoostCore\Sync\InstalledPackages;
use SanderMuller\BoostCore\Sync\PackageInfo;
use SanderMuller\BoostCore\Sync\SyncEngine;
use SanderMuller\BoostCore\Sync\SyncReporter;
use SanderMuller\BoostCore\Sync\SyncResult;
use SanderMuller\BoostCore\Sync\WrapperEntryPoints;
use SanderMuller\BoostCore\Tests\Doubles\Remote\FakeHttpTransport;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;

// Doctor checks the user-scope copies under HOME. Point HOME at an empty temp
// dir so no doctor test reads the real home directory.
beforeEach(function (): void {
    $this->previousHome = getenv('HOME');
    $this->doctorHome = sys_get_temp_dir() . '/boost-doctor-home-' . bin2hex(random_bytes(8));
    mkdir($this->doctorHome, 0o755, recursive: true);
    putenv('HOME=' . $this->doctorHome);
});

afterEach(function (): void {
    putenv(is_string($this->previousHome) ? 'HOME=' . $this->previousHome : 'HOME');
    if (is_string($this->doctorHome)) {
        cleanupTestDir($this->doctorHome);
    }
});

function doctorTempProject(string $boostBody): string
{
    $dir = sys_get_temp_dir() . '/boost-doctor-' . bin2hex(random_bytes(8));
    mkdir($dir, 0o755, recursive: true);
    // PathRepoDetector resolves `$projectRoot/vendor/` via realpath() and
    // returns empty if that directory doesn't exist — so tests asserting
    // the --check-versions path-repo flow need a vendor/ stub here.
    mkdir($dir . '/vendor', 0o755, recursive: true);
    file_put_contents(
        $dir . '/boost.php',
        "<?php\nuse SanderMuller\\BoostCore\\Config\\BoostConfig;\nuse SanderMuller\\BoostCore\\Enums\\Agent;\nuse SanderMuller\\BoostCore\\Skills\\Remote\\RemoteSkillSource;\nreturn {$boostBody};\n",
    );

    return $dir;
}

function doctorCleanup(string $dir): void
{
    if (is_dir($dir)) {
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $f */
        foreach ($iter as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }

        @rmdir($dir);
    }
}

/**
 * @return array{exit: int, display: string}
 */
function runDoctor(string $dir, ?string $cacheRoot = null): array
{
    if ($cacheRoot !== null) {
        putenv('BOOST_CACHE_HOME=' . $cacheRoot);
    }

    $command = new DoctorCommand();
    $app = new ComposerApplication();
    $app->addCommand($command);

    $tester = new CommandTester($command);
    $exit = $tester->execute(['--working-dir' => $dir]);

    if ($cacheRoot !== null) {
        putenv('BOOST_CACHE_HOME');
    }

    return ['exit' => $exit, 'display' => $tester->getDisplay()];
}

/**
 * @return array{exit: int, display: string}
 */
function runDoctorWithOption(string $dir, string $option): array
{
    $command = new DoctorCommand();
    $app = new ComposerApplication();
    $app->addCommand($command);

    $tester = new CommandTester($command);
    $exit = $tester->execute(['--working-dir' => $dir, $option => true]);

    return ['exit' => $exit, 'display' => $tester->getDisplay()];
}

/** Seed the cache with one resolved-ref slot containing a skill, so the doctor reports it as `cached`. */
function doctorSeedCachedSkill(string $cacheRoot, string $source, string $resolvedRef, string $skillName): void
{
    $slug = str_replace('/', '__', $source);
    $skillDir = $cacheRoot . '/boost/remote-skills/' . $slug . '/' . $resolvedRef . '/' . $skillName;
    mkdir($skillDir, 0o755, recursive: true);
    file_put_contents($skillDir . '/SKILL.md', "---\nname: {$skillName}\n---\nBody.");
}

it('doctor: omits the remote-skill section when no sources are declared', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        $result = runDoctor($dir);
        // Asserting the exit code AND the title proves the absence assertion isn't passing
        // because doctor crashed before reaching the remote-skill section.
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->toContain('boost-core doctor')
            ->and($result['display'])->not->toContain('Remote skill sources');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: reports pinned vs moving refs and cache presence', function (): void {
    $cacheRoot = sys_get_temp_dir() . '/boost-doctor-cache-' . bin2hex(random_bytes(6));
    mkdir($cacheRoot, 0o755, recursive: true);

    // Pinned (v1.0.0) — pre-seed cache so it reports `cached`.
    // Moving (main) — no cache → reports `not cached`.
    doctorSeedCachedSkill($cacheRoot, 'peterfox/agent-skills', 'v1.0.0', 'composer-upgrade');

    $body = "BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withRemoteSkills([\n"
        . "    RemoteSkillSource::githubBundle('peterfox/agent-skills', 'v1.0.0', ['composer-upgrade']),\n"
        . "    RemoteSkillSource::githubPath('acme/skills', 'main', ['grilled' => 'skills/grilled']),\n"
        . '])';
    $dir = doctorTempProject($body);

    try {
        $result = runDoctor($dir, $cacheRoot);

        expect($result['display'])
            ->toContain('Remote skill sources')
            ->toContain('peterfox/agent-skills@v1.0.0')
            ->toContain('acme/skills@main')
            ->toContain('⚠ moving ref')
            ->toContain('cached')
            ->toContain('not cached')
            ->toContain('Moving refs re-resolve');
    } finally {
        doctorCleanup($dir);
        doctorCleanup($cacheRoot);
    }
});

it('doctor: surfaces the BOOST_GITHUB_TOKEN note above the source-count threshold', function (): void {
    // 4 sources triggers the anonymous-auth nudge.
    $body = "BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withRemoteSkills([\n"
        . "    RemoteSkillSource::githubBundle('a/one', 'v1', ['s']),\n"
        . "    RemoteSkillSource::githubBundle('b/two', 'v1', ['s']),\n"
        . "    RemoteSkillSource::githubBundle('c/three', 'v1', ['s']),\n"
        . "    RemoteSkillSource::githubBundle('d/four', 'v1', ['s']),\n"
        . '])';
    $dir = doctorTempProject($body);
    putenv('BOOST_GITHUB_TOKEN'); // ensure unset

    try {
        $result = runDoctor($dir);
        expect($result['display'])->toContain('BOOST_GITHUB_TOKEN');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: prints the Codex manual-path note when commands present and Codex selected', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CODEX])');
    try {
        mkdir($dir . '/.ai/commands', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/commands/deploy.md', "---\ndescription: Ship.\n---\n\nBody.\n");

        $result = runDoctor($dir);

        expect($result['exit'])->toBe(0)
            ->and($result['display'])->toContain('Command-emit limitations')
            ->and($result['display'])->toContain('~/.codex/prompts/')
            ->and($result['display'])->not->toContain('.gemini/commands/');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: prints the Gemini manual-path note when commands present and Gemini selected', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::GEMINI])');
    try {
        mkdir($dir . '/.ai/commands', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/commands/deploy.md', "---\ndescription: Ship.\n---\n\nBody.\n");

        $result = runDoctor($dir);

        expect($result['exit'])->toBe(0)
            ->and($result['display'])->toContain('Command-emit limitations')
            ->and($result['display'])->toContain('.gemini/commands/')
            ->and($result['display'])->toContain('TOML')
            ->and($result['display'])->not->toContain('~/.codex/prompts/');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: prints the Antigravity manual-path note when commands present and Antigravity selected', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::ANTIGRAVITY])');
    try {
        mkdir($dir . '/.ai/commands', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/commands/deploy.md', "---\ndescription: Ship.\n---\n\nBody.\n");

        $result = runDoctor($dir);

        expect($result['exit'])->toBe(0)
            ->and($result['display'])->toContain('Command-emit limitations')
            ->and($result['display'])->toContain('Antigravity')
            ->and($result['display'])->not->toContain('~/.codex/prompts/')
            ->and($result['display'])->not->toContain('.gemini/commands/');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: omits the command-emit limitations section when no .ai/commands/ exists', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CODEX, Agent::GEMINI])');
    try {
        $result = runDoctor($dir);
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->not->toContain('Command-emit limitations');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: omits the command-emit limitations section when neither Codex nor Gemini is selected', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.ai/commands', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/commands/deploy.md', "Body.\n");

        $result = runDoctor($dir);
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->not->toContain('Command-emit limitations');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: prints both notes when commands present and both Codex AND Gemini selected', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CODEX, Agent::GEMINI])');
    try {
        mkdir($dir . '/.ai/commands', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/commands/deploy.md', "Body.\n");

        $result = runDoctor($dir);
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->toContain('Command-emit limitations')
            ->and($result['display'])->toContain('~/.codex/prompts/')
            ->and($result['display'])->toContain('.gemini/commands/');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: ignores non-.md files in .ai/commands/ for limitation triggering', function (): void {
    // Regression guard — only `.md` is a Phase 1 command source. A stray
    // `.txt` / `.bak` / dotfile in `.ai/commands/` must NOT trigger the
    // limitations section, since it isn't going to be emitted anyway.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CODEX])');
    try {
        mkdir($dir . '/.ai/commands', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/commands/notes.txt', "Not a command.\n");
        file_put_contents($dir . '/.ai/commands/.DS_Store', '');

        $result = runDoctor($dir);
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->not->toContain('Command-emit limitations');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: omits the limitations section for Kiro alone — Kiro has a native (skill-shaped) command emit', function (): void {
    // Regression guard: Kiro is intentionally NOT in the limitations
    // list, because KiroTarget::planCommands() emits each command as
    // a `.kiro/skills/<name>/SKILL.md`. A future regression that mistakenly
    // adds Kiro to the manual-path lines would tell users to author Kiro
    // commands manually even though boost-core syncs them.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::KIRO])');
    try {
        mkdir($dir . '/.ai/commands', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/commands/deploy.md', "Body.\n");

        $result = runDoctor($dir);
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->not->toContain('Command-emit limitations');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: surfaces the limitations note when a nested command (.ai/commands/sub/deploy.md) exists', function (): void {
    // Regression for code-review finding #2 — doctor must mirror
    // CommandLoader's recursive Finder scan, not a one-level scandir.
    // A command in a subdirectory IS emitted by sync; doctor must agree.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CODEX])');
    try {
        mkdir($dir . '/.ai/commands/sub', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/commands/sub/deploy.md', "Body.\n");

        $result = runDoctor($dir);
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->toContain('Command-emit limitations')
            ->and($result['display'])->toContain('~/.codex/prompts/');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor --check-versions: omits section by default (offline-only) and adds it when the flag is passed', function (): void {
    // Routine `boost doctor` stays fully offline — the path-repo section
    // only renders behind the explicit opt-in. Inject an empty
    // InstalledPackages so the assertion holds regardless of the
    // boost-core working-dir test runner's own installed family packages
    // (which DO live outside the temp project's vendor/ and would be
    // flagged with the real fromComposer() reader).
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        $offline = runDoctor($dir);
        expect($offline['exit'])->toBe(0)
            ->and($offline['display'])->not->toContain('Path-repo version check');

        $command = new DoctorCommand(
            injectedPackages: new InstalledPackages([]),
        );
        $app = new ComposerApplication();
        $app->addCommand($command);
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--working-dir' => $dir, '--check-versions' => true]);

        expect($exit)->toBe(0)
            ->and($tester->getDisplay())->toContain('Path-repo version check')
            ->and($tester->getDisplay())->toContain('No family packages installed from a path repo.');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor --check-versions: flags a shadowed family package with the ⚠ Packagist newer indicator', function (): void {
    // Happy path the unit-test trio could not reach without DI on
    // DoctorCommand. Wire an InstalledPackages fake with a sibling-
    // pathed family package + a FakeHttpTransport returning a newer
    // Packagist version → assert the row + flag.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    $sibling = sys_get_temp_dir() . '/sibling-boost-core-' . bin2hex(random_bytes(8));
    mkdir($sibling, 0o755, recursive: true);

    try {
        $fakePackages = new InstalledPackages([
            'sandermuller/boost-core' => new PackageInfo(
                name: 'sandermuller/boost-core',
                version: '0.7.0',
                installPath: $sibling,
            ),
        ]);

        $url = 'https://repo.packagist.org/p2/sandermuller/boost-core.json';
        $body = (string) json_encode([
            'packages' => [
                'sandermuller/boost-core' => [
                    ['version' => '0.7.1', 'version_normalized' => '0.7.1.0'],
                ],
            ],
        ]);
        $fakeTransport = (new FakeHttpTransport())
            ->expect($url, new HttpResponse(200, $body, [], $url));

        $command = new DoctorCommand(
            packagist: new PackagistVersionLookup($fakeTransport),
            injectedPackages: $fakePackages,
        );
        $app = new ComposerApplication();
        $app->addCommand($command);
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--working-dir' => $dir, '--check-versions' => true]);

        $display = $tester->getDisplay();
        expect($exit)->toBe(0)
            ->and($display)->toContain('Path-repo version check')
            ->and($display)->toContain('sandermuller/boost-core')
            ->and($display)->toContain('0.7.0')
            ->and($display)->toContain('0.7.1')
            ->and($display)->toContain('Packagist newer');
    } finally {
        doctorCleanup($dir);
        @rmdir($sibling);
    }
});

it('doctor --check-versions: no ⚠ when installed equals Packagist latest stable', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    $sibling = sys_get_temp_dir() . '/sibling-boost-core-' . bin2hex(random_bytes(8));
    mkdir($sibling, 0o755, recursive: true);

    try {
        $fakePackages = new InstalledPackages([
            'sandermuller/boost-core' => new PackageInfo(
                name: 'sandermuller/boost-core',
                version: '0.7.1',
                installPath: $sibling,
            ),
        ]);

        $url = 'https://repo.packagist.org/p2/sandermuller/boost-core.json';
        $body = (string) json_encode([
            'packages' => [
                'sandermuller/boost-core' => [
                    ['version' => '0.7.1', 'version_normalized' => '0.7.1.0'],
                ],
            ],
        ]);
        $fakeTransport = (new FakeHttpTransport())
            ->expect($url, new HttpResponse(200, $body, [], $url));

        $command = new DoctorCommand(
            packagist: new PackagistVersionLookup($fakeTransport),
            injectedPackages: $fakePackages,
        );
        $app = new ComposerApplication();
        $app->addCommand($command);
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--working-dir' => $dir, '--check-versions' => true]);

        $display = $tester->getDisplay();
        expect($exit)->toBe(0)
            ->and($display)->toContain('Path-repo version check')
            ->and($display)->not->toContain('Packagist newer');
    } finally {
        doctorCleanup($dir);
        @rmdir($sibling);
    }
});

it('doctor --check-versions: surfaces "lookup failed" without ⚠ when Packagist call returns null', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    $sibling = sys_get_temp_dir() . '/sibling-boost-core-' . bin2hex(random_bytes(8));
    mkdir($sibling, 0o755, recursive: true);

    try {
        $fakePackages = new InstalledPackages([
            'sandermuller/boost-core' => new PackageInfo(
                name: 'sandermuller/boost-core',
                version: '0.7.0',
                installPath: $sibling,
            ),
        ]);

        $url = 'https://repo.packagist.org/p2/sandermuller/boost-core.json';
        $fakeTransport = (new FakeHttpTransport())
            ->expect($url, new HttpResponse(503, '', [], $url));

        $command = new DoctorCommand(
            packagist: new PackagistVersionLookup($fakeTransport),
            injectedPackages: $fakePackages,
        );
        $app = new ComposerApplication();
        $app->addCommand($command);
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--working-dir' => $dir, '--check-versions' => true]);

        $display = $tester->getDisplay();
        expect($exit)->toBe(0)
            ->and($display)->toContain('lookup failed')
            ->and($display)->not->toContain('Packagist newer');
    } finally {
        doctorCleanup($dir);
        @rmdir($sibling);
    }
});

it('0.10.0 entry-point mismatch: emits banner-warning when project-boost-laravel is installed and doctor runs via bare CLI', function (): void {
    // The wrong-entry-point detection: if sandermuller/project-boost-laravel
    // is in the installed package set + boost doctor is invoked (via bare
    // CLI by construction — the wrapper has its own command surfaces),
    // emit the cross-agent-capability-asymmetry banner.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    $sibling = sys_get_temp_dir() . '/sibling-pbl-' . bin2hex(random_bytes(8));
    mkdir($sibling, 0o755, recursive: true);

    try {
        $fakePackages = new InstalledPackages([
            'sandermuller/project-boost-laravel' => new PackageInfo(
                name: 'sandermuller/project-boost-laravel',
                version: '0.3.6',
                installPath: $sibling,
            ),
        ]);

        $command = new DoctorCommand(
            injectedPackages: $fakePackages,
        );
        $app = new ComposerApplication();
        $app->addCommand($command);
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--working-dir' => $dir]);

        // Strip Symfony's hard-wraps from the WARNING block — banner-long
        // messages get split mid-phrase, which breaks naive substring checks.
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        expect($exit)->toBe(0)
            ->and($display)->toContain('Entry-point mismatch')
            ->and($display)->toContain('project-boost-laravel')
            ->and($display)->toContain('cross-agent capability asymmetry')
            ->and($display)->toContain('php artisan project-boost:sync');
    } finally {
        doctorCleanup($dir);
        @rmdir($sibling);
    }
});

it('0.10.0 entry-point mismatch: omits banner when project-boost-laravel is NOT installed (non-Laravel projects unaffected)', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        $command = new DoctorCommand(
            injectedPackages: new InstalledPackages([]),
        );
        $app = new ComposerApplication();
        $app->addCommand($command);
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--working-dir' => $dir]);

        expect($exit)->toBe(0)
            ->and($tester->getDisplay())->not->toContain('Entry-point mismatch')
            ->and($tester->getDisplay())->not->toContain('cross-agent capability asymmetry');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.10.1 --check-stale-paths: omits section by default (opt-in only)', function (): void {
    // Default `boost doctor` invocation must not render the audit section —
    // routine usage stays focused on drift + allowlist. Stale-paths audit
    // is legacy-migration-triage, opt-in via the flag.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::COPILOT])');
    // Create a retired path on disk so the section, if it WERE to fire,
    // would have content. Asserting the section absence is then strict.
    mkdir($dir . '/.github', 0o755, recursive: true);
    file_put_contents($dir . '/.github/copilot-instructions.md', 'legacy');
    try {
        $result = runDoctor($dir);
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->not->toContain('Stale paths');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.10.1 --check-stale-paths: lists retired-registry paths present on disk when Copilot active', function (): void {
    // Operator upgraded past the 0.9.0 / 0.9.1 retirement boundaries with
    // Copilot still in the active agent set. The legacy files on disk
    // should surface — exactly the paths sync's cleanup pass will delete
    // on the next run. Read-only here.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::COPILOT])');
    mkdir($dir . '/.github/skills', 0o755, recursive: true);
    file_put_contents($dir . '/.github/copilot-instructions.md', 'legacy 0.9.0 file');
    file_put_contents($dir . '/.github/skills/legacy-skill.md', 'legacy 0.9.1 file');
    try {
        $result = runDoctorWithOption($dir, '--check-stale-paths');
        $display = preg_replace('/\s+/', ' ', $result['display']) ?? '';
        expect($result['exit'])->toBe(0)
            ->and($display)->toContain('Stale paths')
            ->and($display)->toContain('.github/copilot-instructions.md')
            ->and($display)->toContain('.github/skills')
            ->and($display)->toContain('Next `vendor/bin/boost sync` will delete');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.10.1 --check-stale-paths: clean message when registry paths are absent', function (): void {
    // Operator already on the modern emit surface — no legacy artifacts on
    // disk. Section renders the clean-positive so the opt-in invocation
    // confirms the audit ran (not skipped silently).
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::COPILOT])');
    try {
        $result = runDoctorWithOption($dir, '--check-stale-paths');
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->toContain('Stale paths')
            ->and($result['display'])->toContain('Clean');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.10.1 --check-conventions: NO-schemas-published case does NOT triage as "all declarations malformed" (codex-review regression guard)', function (): void {
    // codex-review caught a 0.10.1-draft regression: SchemaDiscovery's
    // noise-collapse summary INFO populated the diagnostics list even when
    // no vendor shipped a malformed schema. DoctorCommand::reportConventions
    // pre-fix branched on `sources === [] && diagnostics !== []` as "all
    // malformed", false-positive-triaging a clean "no schemas published yet"
    // project. Filter-by-level fix: only warning/error diagnostics route
    // through the malformed branch.
    $vendorPath = sys_get_temp_dir() . '/no-schema-vendor-' . bin2hex(random_bytes(8));
    mkdir($vendorPath, 0o755, recursive: true);
    file_put_contents($vendorPath . '/composer.json', (string) json_encode([
        'name' => 'vendor/no-schema',
        'extra' => ['boost' => ['skills' => 'resources/boost/skills']],
    ]));

    $dir = doctorTempProject(
        "BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withAllowedVendors(['vendor/no-schema'])",
    );
    try {
        $command = new DoctorCommand(
            injectedPackages: new InstalledPackages([
                'vendor/no-schema' => new PackageInfo(
                    name: 'vendor/no-schema',
                    version: '1.0.0',
                    installPath: $vendorPath,
                ),
            ]),
        );
        $app = new ComposerApplication();
        $app->addCommand($command);
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--working-dir' => $dir, '--check-conventions' => true]);

        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        expect($exit)->toBe(0)
            ->and($display)->toContain('Project Conventions')
            ->and($display)->toContain('No conventions schemas declared')
            ->and($display)->not->toContain('all declarations malformed');
    } finally {
        doctorCleanup($dir);
        doctorCleanup($vendorPath);
    }
});

it('0.10.1 --check-stale-paths: scoped-not-applicable when Copilot is NOT in active agents (registry is Copilot-scoped)', function (): void {
    // Registry entries are Copilot-emitted; absence of Copilot in
    // withAgents() means sync has no cleanup intent for these paths.
    // The audit explicitly says "nothing to audit" rather than silently
    // returning clean — the latter would lie when a non-Copilot project
    // happens to have a `.github/skills/` from an unrelated source.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    mkdir($dir . '/.github/skills', 0o755, recursive: true);
    file_put_contents($dir . '/.github/copilot-instructions.md', 'unrelated content');
    try {
        $result = runDoctorWithOption($dir, '--check-stale-paths');
        $display = preg_replace('/\s+/', ' ', $result['display']) ?? '';
        expect($result['exit'])->toBe(0)
            ->and($display)->toContain('Stale paths')
            ->and($display)->toContain('Copilot not in active agents')
            ->and($display)->not->toContain('.github/copilot-instructions.md');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.12.0 exclude-key surfacing: bare-name withExcludedSkills entry is flagged as a silent no-op', function (): void {
    // `withExcludedSkills(['pre-release'])` silently does nothing — the key
    // must be `vendor/package:pre-release`. Doctor surfaces the bare-name
    // mismatch so the operator can fix the key.
    $dir = doctorTempProject(
        "BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withExcludedSkills(['pre-release'])",
    );
    try {
        $result = runDoctor($dir);
        $display = preg_replace('/\s+/', ' ', $result['display']) ?? '';
        expect($result['exit'])->toBe(0)
            ->and($display)->toContain('Exclude keys')
            ->and($display)->toContain('withExcludedSkills(): `pre-release`')
            ->and($display)->toContain('bare name');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.12.0 exclude-key surfacing: a well-formed `vendor/package:name` exclude is NOT flagged (no false positive — codex P2: remote/injected excludes are valid too)', function (): void {
    // We flag ONLY bare names. A `vendor/package:name` key is well-formed even
    // if the vendor isn't in withAllowedVendors() — it could be a remote-skill
    // (withRemoteSkills, owner/repo:name) or injected-vendor key. Flagging it
    // would false-positive on those supported configs + on every valid exclude
    // (a valid exclude removes its item from the resolved set).
    $dir = doctorTempProject(
        "BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withExcludedGuidelines(['acme/nope:ghost'])",
    );
    try {
        $result = runDoctor($dir);
        $display = preg_replace('/\s+/', ' ', $result['display']) ?? '';
        expect($result['exit'])->toBe(0)
            ->and($display)->toContain('Exclude keys')
            ->and($display)->toContain('well-formed')
            ->and($display)->not->toContain('withExcludedGuidelines(): `acme/nope:ghost`');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.12.0 exclude-key surfacing: section omitted entirely when no excludes declared', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        $result = runDoctor($dir);
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->not->toContain('Exclude keys');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.16.0 conventions-token leak: reports a surviving boost:conv fence in an emitted file', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        // A surviving opt-in fence info-string in emitted output = definitive leak
        // (a 0.15+ engine would have stripped it on processing).
        file_put_contents($dir . '/AGENTS.md', "# Project\n\n```yaml boost:conv\npatterns:\n  - main\n```\n");

        $result = runDoctor($dir);
        $display = preg_replace('/\s+/', ' ', $result['display']) ?? '';

        expect($result['exit'])->toBe(0) // doctor is advisory — never fails the build
            ->and($display)->toContain('Conventions tokens')
            ->and($display)->toContain('leaked conventions token')
            ->and($display)->toContain('AGENTS.md');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.16.0 conventions-token leak: clean project reports no leaks', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        file_put_contents($dir . '/AGENTS.md', "# Project\n\nNo tokens here.\n");

        $result = runDoctor($dir);
        $display = preg_replace('/\s+/', ' ', $result['display']) ?? '';

        expect($result['exit'])->toBe(0)
            ->and($display)->toContain('No leaked conventions tokens');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: reports the both-configs ambiguity as a section and fails cleanly (#89)', function (): void {
    $dir = sys_get_temp_dir() . '/boost-doctor-ambig-' . bin2hex(random_bytes(8));
    mkdir($dir . '/.config', 0o755, recursive: true);
    mkdir($dir . '/vendor', 0o755, recursive: true);
    $body = '<?php return ' . BoostConfig::class . '::configure();';
    file_put_contents($dir . '/boost.php', $body);
    file_put_contents($dir . '/.config/boost.php', $body);

    try {
        $result = runDoctor($dir);
        expect($result['exit'])->toBe(1)
            ->and($result['display'])->toContain('Config location')
            ->and($result['display'])->toContain('Two boost configs found');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: resolves and names a .config/boost.php config (#89)', function (): void {
    $dir = sys_get_temp_dir() . '/boost-doctor-cfgdir-' . bin2hex(random_bytes(8));
    mkdir($dir . '/.config', 0o755, recursive: true);
    mkdir($dir . '/vendor', 0o755, recursive: true);
    file_put_contents(
        $dir . '/.config/boost.php',
        "<?php\nuse SanderMuller\\BoostCore\\Config\\BoostConfig;\nuse SanderMuller\\BoostCore\\Enums\\Agent;\nreturn BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE]);\n",
    );

    try {
        $result = runDoctor($dir);
        // Exit 0 means the config loaded + every section ran; the `Config:` line
        // (writeln, not wrapped) names the resolved path. Avoid asserting the
        // success()-block "parses cleanly" text — SymfonyStyle word-wraps it at
        // width 80, so a long temp path can split the substring across a newline.
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->toContain('.config/boost.php');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: --config loads an explicit config path, overriding auto-discovery (#89)', function (): void {
    $dir = sys_get_temp_dir() . '/boost-doctor-cfgflag-' . bin2hex(random_bytes(8));
    mkdir($dir . '/vendor', 0o755, recursive: true);
    mkdir($dir . '/custom', 0o755, recursive: true);
    // No root or .config/ boost.php — only a custom-named file the flag points at.
    file_put_contents(
        $dir . '/custom/my-boost.php',
        "<?php\nuse SanderMuller\\BoostCore\\Config\\BoostConfig;\nuse SanderMuller\\BoostCore\\Enums\\Agent;\nreturn BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE]);\n",
    );

    $command = new DoctorCommand();
    $app = new ComposerApplication();
    $app->addCommand($command);

    $tester = new CommandTester($command);

    try {
        $exit = $tester->execute(['--working-dir' => $dir, '--config' => 'custom/my-boost.php']);
        $display = $tester->getDisplay();
        // Exit 0 proves the explicit config loaded + all sections ran; the
        // `Config:` line (writeln) names it. Don't assert the success()-block
        // "parses cleanly" — it word-wraps at width 80 and a long temp path
        // splits the substring across a newline (green locally, red on CI).
        expect($exit)->toBe(0)
            ->and($display)->toContain('custom/my-boost.php')
            // The drift section must use the SAME override, not fall back to
            // auto-discovery (which would fail — there is no root/.config config).
            ->and($display)->not->toContain('Could not check drift');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: surfaces a guideline with no registered renderer as a skip warning (#85)', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.ai/guidelines', 0o755, recursive: true);
        // No BladeRenderer registered → this is silently dropped by the loader;
        // doctor must surface it (the silent-capability-loss health check).
        file_put_contents($dir . '/.ai/guidelines/styling.blade.php', "---\nname: styling\n---\nBlade.");

        $result = runDoctor($dir);

        // Assert the file path (a single token — wrap-safe in SymfonyStyle's
        // warning block, unlike a multi-word phrase).
        expect($result['exit'])->toBe(0)
            ->and($result['display'])->toContain('styling.blade.php');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: stays quiet about source rendering when every guideline is .md (#85)', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.ai/guidelines', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/guidelines/team.md', "---\nname: team\n---\nBody.");

        $result = runDoctor($dir);

        expect($result['exit'])->toBe(0)
            ->and($result['display'])->not->toContain('no renderer registered');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: surfaces an unrenderable ALLOWLISTED-VENDOR source, matching what sync drops (#87 codex P2)', function (): void {
    $dir = doctorTempProject("BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withAllowedVendors(['acme/x'])");
    $vendor = sys_get_temp_dir() . '/boost-doctor-vendor-' . bin2hex(random_bytes(8));
    mkdir($vendor . '/resources/boost/skills/templated', 0o755, recursive: true);
    file_put_contents($vendor . '/composer.json', json_encode(['name' => 'acme/x'], JSON_THROW_ON_ERROR));
    file_put_contents($vendor . '/resources/boost/skills/templated/SKILL.blade.php', "---\nname: templated\n---\nBlade.");

    $packages = new InstalledPackages([
        'acme/x' => new PackageInfo('acme/x', '1.0.0', $vendor),
    ]);

    try {
        $command = new DoctorCommand(injectedPackages: $packages);
        $app = new ComposerApplication();
        $app->addCommand($command);
        $tester = new CommandTester($command);
        $exit = $tester->execute(['--working-dir' => $dir]);

        expect($exit)->toBe(0)
            ->and($tester->getDisplay())->toContain('SKILL.blade.php');
    } finally {
        doctorCleanup($dir);
        doctorCleanup($vendor);
    }
});

it('0.18.1 doctor: reports the runtime manifest at root .boost/ for the default layout', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        $command = new DoctorCommand(injectedPackages: new InstalledPackages([]));
        $tester = new CommandTester($command);
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        expect($display)->toContain('Runtime manifest: .boost/manifest.json');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.18.1 doctor: reports the runtime manifest at .config/boost/ for the .config/ layout', function (): void {
    $dir = sys_get_temp_dir() . '/boost-doctor-cfg-' . bin2hex(random_bytes(8));
    mkdir($dir . '/.config', 0o755, recursive: true);
    mkdir($dir . '/vendor', 0o755, recursive: true);
    file_put_contents(
        $dir . '/.config/boost.php',
        "<?php\nuse SanderMuller\\BoostCore\\Config\\BoostConfig;\nuse SanderMuller\\BoostCore\\Enums\\Agent;\nreturn BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE]);\n",
    );
    try {
        $command = new DoctorCommand(injectedPackages: new InstalledPackages([]));
        $tester = new CommandTester($command);
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        expect($display)->toContain('Runtime manifest: .config/boost/manifest.json');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.18.1 doctor: omits the runtime-manifest line when gitignore management is disabled (codex P3 — no manifest is used)', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withGitignoreManagement(false)');
    try {
        $command = new DoctorCommand(injectedPackages: new InstalledPackages([]));
        $tester = new CommandTester($command);
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        expect($display)->not->toContain('Runtime manifest:');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.23.0 reportDrift is wrapper-aware: never recommends the destructive bare `boost sync` on a project-boost-laravel project (collectiq cuiqtty0)', function (): void {
    // A never-synced project with a host skill source drifts under a bare check-sync.
    // On a WRAPPER project that bare-CLI diff is expected (the wrapper composes the
    // emit surface), so doctor must NOT steer at `vendor/bin/boost sync` — that
    // command overwrites the wrapper-composed guidance with the degraded bare version.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    mkdir($dir . '/.ai/skills', 0o755, recursive: true);
    file_put_contents($dir . '/.ai/skills/foo.md', "---\nname: foo\n---\nbody\n");

    try {
        $packages = new InstalledPackages([
            'sandermuller/project-boost-laravel' => new PackageInfo(
                name: 'sandermuller/project-boost-laravel',
                version: '0.9.0',
                installPath: $dir,
            ),
        ]);
        $command = new DoctorCommand(injectedPackages: $packages);
        $tester = new CommandTester($command);
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('php artisan project-boost:sync --dry-run')
            ->and($display)->toContain('Do NOT run')
            // the destructive generic recommendation must NOT fire on a wrapper project
            ->and($display)->not->toContain('would change. Run `vendor/bin/boost sync`');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.23.0 reportDrift keeps the plain `boost sync` recommendation on a NON-wrapper project', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    mkdir($dir . '/.ai/skills', 0o755, recursive: true);
    file_put_contents($dir . '/.ai/skills/foo.md', "---\nname: foo\n---\nbody\n");

    try {
        $command = new DoctorCommand(injectedPackages: new InstalledPackages([]));
        $tester = new CommandTester($command);
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('would change. Run `vendor/bin/boost sync`')
            ->and($display)->not->toContain('project-boost:sync --dry-run');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.23.0 reportUnrenderableSources is wrapper-aware: downgrades the no-renderer skip to a note on a wrapper project (mijntp)', function (): void {
    // A host .blade.php guideline has no BARE-CLI renderer, but the wrapper Blade-renders
    // it under `php artisan project-boost:sync`, so doctor must downgrade the bare-CLI
    // "no renderer" warning to an informational note (not silent data loss).
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    mkdir($dir . '/.ai/guidelines', 0o755, recursive: true);
    file_put_contents($dir . '/.ai/guidelines/conventions.blade.php', "Conventions guideline\n");

    try {
        $packages = new InstalledPackages([
            'sandermuller/project-boost-laravel' => new PackageInfo(
                name: 'sandermuller/project-boost-laravel',
                version: '0.9.0',
                installPath: $dir,
            ),
        ]);
        $command = new DoctorCommand(injectedPackages: $packages);
        $tester = new CommandTester($command);
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        // The note framing only exists on the wrapper path (the non-wrapper path
        // emits a bare [WARNING] instead). Assert phrases that survive the [NOTE]
        // block's `! ` line-wrap prefixes.
        expect($display)->toContain('project-boost-laravel is installed')
            ->and($display)->toContain('the wrapper Blade-renders them under')
            ->and($display)->toContain('conventions.blade.php');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.23.2 reportUnrenderableSources keeps a NON-blade unrenderable as a WARNING even on a wrapper project (codex P2)', function (): void {
    // The wrapper only registers a Blade renderer — a genuinely-unsupported source
    // (e.g. .rst) is skipped by both entry points, so it must NOT be downgraded to
    // "the wrapper renders it". A .blade.php skip in the same run still downgrades.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    mkdir($dir . '/.ai/guidelines', 0o755, recursive: true);
    file_put_contents($dir . '/.ai/guidelines/blade-one.blade.php', "Blade\n");
    file_put_contents($dir . '/.ai/guidelines/notes.rst', "Restructured text\n");

    try {
        $packages = new InstalledPackages([
            'sandermuller/project-boost-laravel' => new PackageInfo(
                name: 'sandermuller/project-boost-laravel',
                version: '0.15.0',
                installPath: $dir,
            ),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        // .blade.php → downgraded note; .rst → genuine [WARNING], not claimed-handled.
        // Bind `notes.rst` to the WARNING block specifically — asserting a bare
        // `[WARNING]` exists is a false pass (the entry-point banner also emits one).
        expect($display)->toContain('the wrapper Blade-renders them under')
            ->and($display)->toContain('blade-one.blade.php')
            ->and($display)->toContain('[WARNING] guideline `notes.rst`');
    } finally {
        doctorCleanup($dir);
    }
});

it('1.0 doctor: reports the laravel/boost coexistence section when laravel/boost + the wrapper are installed', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
            'sandermuller/project-boost-laravel' => new PackageInfo(name: 'sandermuller/project-boost-laravel', version: '0.15.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('laravel/boost coexistence')
            ->and($display)->toContain('project-boost:sync');
    } finally {
        doctorCleanup($dir);
    }
});

it('1.0 doctor: WARNS when laravel/boost is installed WITHOUT the wrapper (wholesale-own-guidance risk)', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        // Single-token assertions are wrap-robust (Symfony WARNING blocks word-wrap).
        expect($display)->toContain('laravel/boost coexistence')
            ->and($display)->toContain('sandermuller/project-boost-laravel');
    } finally {
        doctorCleanup($dir);
    }
});

it('1.1.1 doctor: flags a foreign-seeded guidance file + steers to project-boost:sync (NOT the not-yet-built reconcile)', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    // An AGENTS.md carrying laravel/boost's marker, with no prior boost manifest → not boost-owned.
    file_put_contents($dir . '/AGENTS.md', "# Guidelines\n\n<laravel-boost-guidelines>\nLaravel framework guidance.\n</laravel-boost-guidelines>\n");
    try {
        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
            'sandermuller/project-boost-laravel' => new PackageInfo(name: 'sandermuller/project-boost-laravel', version: '0.15.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('AGENTS.md')
            ->and($display)->toContain('project-boost:sync')
            // must NOT point at the not-yet-built reconcile command (1.1.1 fix).
            ->and($display)->not->toContain('project-boost:reconcile');
    } finally {
        doctorCleanup($dir);
    }
});

it('1.2.0 doctor: NAMES project-boost:reconcile for a foreign-seeded file once the wrapper is >= 1.1.0', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    file_put_contents($dir . '/AGENTS.md', "# Guidelines\n\n<laravel-boost-guidelines>\nLaravel framework guidance.\n</laravel-boost-guidelines>\n");
    try {
        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
            // wrapper 1.1.0 ships the guided takeover → doctor may name it.
            'sandermuller/project-boost-laravel' => new PackageInfo(name: 'sandermuller/project-boost-laravel', version: '1.1.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('AGENTS.md')
            ->and($display)->toContain('project-boost:reconcile');
    } finally {
        doctorCleanup($dir);
    }
});

it('1.2.0 doctor: a dev/unparseable wrapper version falls back to project-boost:sync (conservative — never name a possibly-absent command)', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    file_put_contents($dir . '/AGENTS.md', "# Guidelines\n\n<laravel-boost-guidelines>\nLaravel framework guidance.\n</laravel-boost-guidelines>\n");
    try {
        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
            // dev-main: cannot prove reconcile exists → must NOT name it.
            'sandermuller/project-boost-laravel' => new PackageInfo(name: 'sandermuller/project-boost-laravel', version: 'dev-main', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('project-boost:sync')
            ->and($display)->not->toContain('project-boost:reconcile');
    } finally {
        doctorCleanup($dir);
    }
});

it('1.0 reportUnrenderableSources: a wrapper project with ONLY a non-blade source shows NO wrapper note (codex — message embeds `.blade.php` example)', function (): void {
    // Regression: the wrapper downgrade once classified on `str_contains($message,
    // ".blade.php")`, but EVERY skip message embeds the advisory example
    // "a BladeRenderer for `.blade.php`". So a project with only a `.rst` source
    // would wrongly emit the wrapper "Blade-renders them" note and suppress the
    // genuine data-loss warning. With NOTHING blade-renderable, that note must
    // not appear at all and the `.rst` must stay a hard warning.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    mkdir($dir . '/.ai/guidelines', 0o755, recursive: true);
    file_put_contents($dir . '/.ai/guidelines/notes.rst', "Restructured text\n");

    try {
        $packages = new InstalledPackages([
            'sandermuller/project-boost-laravel' => new PackageInfo(
                name: 'sandermuller/project-boost-laravel',
                version: '0.15.0',
                installPath: $dir,
            ),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->not->toContain('the wrapper Blade-renders them under')
            ->and($display)->toContain('[WARNING] guideline `notes.rst`');
    } finally {
        doctorCleanup($dir);
    }
});

it('0.23.0 doctor reports dead + live agent-dir symlinks across all agents (project-boost)', function (): void {
    // Scans ALL known agent dirs (incl de-configured) — plant orphans under .cursor/
    // even though only CLAUDE_CODE is configured.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    mkdir($dir . '/.cursor/skills/oldvendor', 0o755, recursive: true);
    symlink($dir . '/gone-' . bin2hex(random_bytes(4)), $dir . '/.cursor/skills/oldvendor/deadlink'); // target absent → dead
    $liveTarget = $dir . '/livetarget';
    file_put_contents($liveTarget, "x\n");
    symlink($liveTarget, $dir . '/.cursor/skills/oldvendor/livelink'); // resolves → live

    try {
        $command = new DoctorCommand(injectedPackages: new InstalledPackages([]));
        $tester = new CommandTester($command);
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('Agent-dir symlinks')
            ->and($display)->toContain('deadlink')
            ->and($display)->toContain('livelink')
            ->and($display)->toContain('preserved by design')
            // 1.0: the cleanup `find` derives its roots from the reported paths
            // (`.cursor` here), not a hardcoded `.claude .agents .cursor` triplet —
            // `.agents` is absent (no Codex/Copilot link reported). Absence assertion
            // is wrap-robust (Symfony NOTE blocks inject `! ` line-prefixes).
            ->and($display)->not->toContain('.agents');
    } finally {
        doctorCleanup($dir);
    }
});

// ============================================================================
// Skill-dependency section (`metadata.boost-requires`).
// ============================================================================

it('doctor surfaces an unsatisfied skill dependency', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withAllowedVendors(["acme/pack"])');
    try {
        $path = $dir . '/vendor/acme/pack';
        mkdir($path . '/resources/boost/skills', 0o755, recursive: true);
        file_put_contents($path . '/composer.json', '{"name":"acme/pack","type":"library"}');
        file_put_contents(
            $path . '/resources/boost/skills/dependent.md',
            "---\nname: dependent\nmetadata:\n  boost-requires: ghost\n---\nBody.\n",
        );

        $command = new DoctorCommand(injectedPackages: new InstalledPackages(['acme/pack' => new PackageInfo('acme/pack', '1.0.0', $path)]));
        $app = new ComposerApplication();
        $app->addCommand($command);
        $tester = new CommandTester($command);
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('Skill dependencies')
            ->and($display)->toContain('does not exist in any source');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor warns when a host copy that satisfies a dependency lacks a file the dependent links to', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withAllowedVendors(["acme/pack"])');
    try {
        $path = $dir . '/vendor/acme/pack';
        mkdir($path . '/resources/boost/skills', 0o755, recursive: true);
        file_put_contents($path . '/composer.json', '{"name":"acme/pack","type":"library"}');
        file_put_contents($path . '/resources/boost/skills/dep.md', "---\nname: dep\n---\nVendor dep.\n");
        file_put_contents(
            $path . '/resources/boost/skills/dependent.md',
            "---\nname: dependent\nmetadata:\n  boost-requires: dep\n---\nRead ../dep/references/x.md\n",
        );
        @mkdir($dir . '/.ai/skills', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/skills/dep.md', "---\nname: dep\n---\nHost dep.\n");

        $command = new DoctorCommand(injectedPackages: new InstalledPackages(['acme/pack' => new PackageInfo('acme/pack', '1.0.0', $path)]));
        $app = new ComposerApplication();
        $app->addCommand($command);
        $tester = new CommandTester($command);
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('Skill dependencies')
            ->and($display)->toContain('does not have: `references/x.md`');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor stays silent on skill dependencies when no skill declares any', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        $result = runDoctor($dir);

        expect($result['display'])->not->toContain('Skill dependencies');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: maps the two colliding `boost` command surfaces and names the herd link trigger', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('php artisan boost:*')
            ->and($display)->toContain('vendor/bin/boost')
            ->and($display)->toContain('herd link');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: flags a skill directory another tool installed into a boost-managed location', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.boost', 0o755, recursive: true);
        file_put_contents($dir . '/.boost/manifest.json', json_encode([
            'version' => 1,
            'generatedBy' => 'boost-core',
            'emitted' => [
                '.claude/skills/ours/SKILL.md' => ['sha256' => str_repeat('a', 64), 'category' => 'skill', 'provenance' => 'engine', 'scope' => 'project'],
            ],
        ], JSON_THROW_ON_ERROR));

        mkdir($dir . '/.claude/skills/ours', 0o755, recursive: true);
        file_put_contents($dir . '/.claude/skills/ours/SKILL.md', "---\nname: ours\n---\nBody.\n");
        mkdir($dir . '/.claude/skills/laravel-best-practices', 0o755, recursive: true);
        file_put_contents($dir . '/.claude/skills/laravel-best-practices/SKILL.md', "---\nname: laravel-best-practices\n---\nForeign.\n");

        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('laravel-best-practices')
            ->and($display)->not->toContain('.claude/skills/ours');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: warns when a host-authored skill name is also claimed in laravel/boost boost.json', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.ai/skills/code-review', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/skills/code-review/SKILL.md', "---\nname: code-review\n---\nHost body.\n");
        file_put_contents($dir . '/boost.json', json_encode(['skills' => ['code-review', 'pennant-development']], JSON_THROW_ON_ERROR));

        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('code-review')
            ->and($display)->toContain('OVERWRITES')
            ->and($display)->not->toContain('pennant-development');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: explains that `.ai/rules` is laravel/boost-owned and not composed by boost-core', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.ai/rules', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/rules/index.md', "# Rules index\n");

        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('.ai/rules/')
            ->and($display)->toContain('.ai/guidelines/');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: says skill dirs exist but are unclassifiable when there is no manifest yet', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        // A project right after laravel/boost `boost:install`: skills on disk, no boost sync yet.
        mkdir($dir . '/.claude/skills/laravel-best-practices', 0o755, recursive: true);
        file_put_contents($dir . '/.claude/skills/laravel-best-practices/SKILL.md', "---\nname: laravel-best-practices\n---\nForeign.\n");

        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('.claude/skills')
            ->and($display)->toContain('ownership manifest yet');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: names `.ai/skills` as laravel/boost adoption glob; no-wrapper project keeps its bundled content', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.ai/skills', 0o755, recursive: true);

        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('user-skill directory')
            ->and($display)->toContain('would then never reach this project');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: warns that a symlinked skill target displaces boost-core output', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.ai/skills/foo', 0o755, recursive: true);
        file_put_contents($dir . '/.ai/skills/foo/SKILL.md', "---\nname: foo\n---\nBody.\n");
        mkdir($dir . '/.claude/skills', 0o755, recursive: true);
        symlink($dir . '/.ai/skills/foo', $dir . '/.claude/skills/foo');

        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('symlink')
            ->and($display)->toContain('.claude/skills/foo');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: on a wrapper project, offers deleting boost.json as the way to stop the automatic re-seed', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.ai/skills', 0o755, recursive: true);

        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
            'sandermuller/project-boost-laravel' => new PackageInfo(name: 'sandermuller/project-boost-laravel', version: '1.1.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('DELETE `boost.json`')
            ->and($display)->toContain('withSkillsPath')
            ->and($display)->toContain('"skills": []');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: on wrapper >= 1.3 says the sync retires boost.json instead of telling the operator to', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.ai/skills', 0o755, recursive: true);

        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
            'sandermuller/project-boost-laravel' => new PackageInfo(name: 'sandermuller/project-boost-laravel', version: '1.3.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('--keep-boost-json')
            ->and($display)->not->toContain('DELETE `boost.json`');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: on wrapper 1.2 still tells the operator to remove boost.json themselves', function (): void {
    // The retire step ships in project-boost-laravel 1.3.0 — `src/Coexistence/` and
    // `--keep-boost-json` do not exist at 1.2.0. Promising automatic archiving there
    // would send the operator looking for a command that cannot run.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    try {
        mkdir($dir . '/.ai/skills', 0o755, recursive: true);

        $packages = new InstalledPackages([
            'laravel/boost' => new PackageInfo(name: 'laravel/boost', version: '2.4.0', installPath: $dir),
            'sandermuller/project-boost-laravel' => new PackageInfo(name: 'sandermuller/project-boost-laravel', version: '1.2.0', installPath: $dir),
        ]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('DELETE `boost.json`')
            ->and($display)->not->toContain('--keep-boost-json');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: refuses to report a clean drift verdict when the sync result carries render errors', function (): void {
    // The engine EXCLUDES a source whose renderer throws (SkillLoader: `continue`
    // past the failure) and records the message in SyncResult::errors. hasDrift()
    // then compares a TRUNCATED source set against disk and finds no difference —
    // so doctor used to print "No drift detected. Generated files match sources."
    // over a run where a source silently dropped out. `boost sync --check` reads
    // hasErrors() on the same result and exits 1; doctor never asked.
    $dir = doctorTempProject(
        "BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withSkillRenderers([new class implements \\SanderMuller\\BoostCore\\Contracts\\SkillRenderer {\n"
        . "    public function extensions(): array { return ['blade.php']; }\n"
        . "    public function render(string \$raw, \\SanderMuller\\BoostCore\\Skills\\Rendering\\RenderContext \$ctx): string { throw new RuntimeException('renderer is not booted'); }\n"
        . '}])',
    );
    mkdir($dir . '/.ai/skills', 0o755, recursive: true);
    file_put_contents($dir . '/.ai/skills/broken.blade.php', "---\nname: broken\n---\nbody\n");

    try {
        // Sync once so the emitted files match — that removes ordinary drift and
        // leaves ONLY the truncated-source-set case behind.
        $sync = new CommandTester(new SyncCommand());
        $sync->execute(['--working-dir' => $dir]);

        $result = runDoctor($dir);

        expect($result['display'])->toContain('skill render failed')
            ->and($result['display'])->not->toContain('No drift detected');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: lists declared wrapper entry points and warns about a reserved claim', function (): void {
    // Doctor is the ONLY surface for a rejected claim — a wrapper author's
    // mistake must not become per-run noise for operators who cannot fix it.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    $packageDir = $dir . '/vendor/acme/wrapper';
    mkdir($packageDir, 0o755, recursive: true);
    file_put_contents($packageDir . '/composer.json', json_encode([
        'name' => 'acme/wrapper',
        'extra' => ['boost' => ['entry-point' => [
            'sync' => 'php artisan acme:sync',
            'doctor' => 'php artisan acme:doctor',
        ]]],
    ], JSON_THROW_ON_ERROR));

    $packages = new InstalledPackages([
        'acme/wrapper' => new PackageInfo('acme/wrapper', '1.0.0', $packageDir),
    ]);

    try {
        $command = new DoctorCommand(injectedPackages: $packages);
        $tester = new CommandTester($command);
        $tester->execute(['--working-dir' => $dir]);
        $display = $tester->getDisplay();

        expect($display)->toContain('php artisan acme:sync')
            ->and($display)->toContain('reserved command')
            ->and($display)->toContain('acme/wrapper');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: names the failed emitter when that is the only reason drift is unassessable', function (): void {
    // `hasErrors()` is true for an ERRORED emitter, but the errors LIST does not
    // contain it. Doctor suppressed its verdict correctly and then said "fix the
    // errors below" above an empty list — the same unread-channel defect it was
    // fixed for, reintroduced one level down.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');

    try {
        $io = new SymfonyStyle(new ArrayInput([]), $output = new BufferedOutput());
        $result = new SyncResult(
            writes: [],
            emitters: [new EmitterResult('Acme\Emitter', 'acme/pkg', EmitterAction::ERRORED, '.mcp.json', 'disk full')],
            errors: [],
            check: true,
        );

        (new SyncReporter())->renderErrors($io, $result, checkOnly: true);
        $display = $output->fetch();

        expect($display)->toContain('Acme\Emitter')
            ->and($display)->toContain('disk full');
    } finally {
        doctorCleanup($dir);
    }
});

it('doctor: reports a contested command and a package whose only claim was rejected', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    $packages = [];
    foreach ([
        'acme/first' => ['sync' => 'php artisan first:sync'],
        'acme/second' => ['sync' => 'php artisan second:sync'],
        'acme/doctor-only' => ['doctor' => 'php artisan third:doctor'],
    ] as $name => $entryPoint) {
        $path = $dir . '/vendor/' . str_replace('/', '__', $name);
        mkdir($path, 0o755, recursive: true);
        file_put_contents($path . '/composer.json', json_encode(
            ['name' => $name, 'extra' => ['boost' => ['entry-point' => $entryPoint]]],
            JSON_THROW_ON_ERROR,
        ));
        $packages[$name] = new PackageInfo($name, '1.0.0', $path);
    }

    try {
        $tester = new CommandTester(new DoctorCommand(injectedPackages: new InstalledPackages($packages)));
        $tester->execute(['--working-dir' => $dir]);
        $display = $tester->getDisplay();

        expect($display)->toContain('More than one installed package claims')
            ->and($display)->toContain('acme/second')
            ->and($display)->toContain('reserved command');
    } finally {
        doctorCleanup($dir);
    }
});

it("doctor: explains why the root package's own entry-point claim is ignored", function (): void {
    // Never silently dropped — a declaration that does nothing and says nothing
    // is the unread-channel shape this engine spent the release fixing.
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    $packageDir = $dir . '/vendor/acme__wrapper';
    mkdir($packageDir, 0o755, recursive: true);
    file_put_contents($packageDir . '/composer.json', json_encode([
        'name' => 'acme/wrapper',
        'extra' => ['boost' => ['entry-point' => ['sync' => 'php artisan acme:sync']]],
    ], JSON_THROW_ON_ERROR));

    try {
        $reporter = new WrapperEntryPointReporter();
        $io = new SymfonyStyle(new ArrayInput([]), $output = new BufferedOutput());
        $map = (new WrapperEntryPoints(
            new InstalledPackages(['acme/wrapper' => new PackageInfo('acme/wrapper', '1.0.0', $packageDir)]),
            rootPackage: 'acme/wrapper',
        ))->discover();
        $reporter->report($io, null, $map);

        // SymfonyStyle hard-wraps the note and gutters each line with `!`, so
        // assert on fragments short enough to survive a wrap.
        $display = (string) preg_replace('/\s+/', ' ', $output->fetch());

        expect($display)->toContain('acme/wrapper')
            ->and($display)->toContain('ignores a package')
            ->and($display)->toContain('projects that INSTALL the package');
    } finally {
        doctorCleanup($dir);
    }
});

it('reports subagent name overlaps under .claude/agents with every colliding path', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    mkdir($dir . '/.claude/agents/boost/vendor__pack', 0o755, recursive: true);
    // Claude Code resolves by `name`, not by path — so a hand-written file at
    // the top level collides with an emitted one in a subfolder.
    file_put_contents($dir . '/.claude/agents/tech-lead-reviewer.md', "---\nname: tech-lead-reviewer\n---\nhand-written\n");
    file_put_contents($dir . '/.claude/agents/boost/vendor__pack/reviewer.md', "---\nname: tech-lead-reviewer\n---\nemitted\n");

    try {
        $tester = new CommandTester(new DoctorCommand(injectedPackages: new InstalledPackages([])));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('Subagent name overlaps')
            ->and($display)->toContain('1 subagent name(s) declared by more than one file')
            ->and($display)->toContain('.claude/agents/tech-lead-reviewer.md')
            ->and($display)->toContain('.claude/agents/boost/vendor__pack/reviewer.md')
            ->and($display)->toContain('boost does not arbitrate');
    } finally {
        doctorCleanup($dir);
    }
});

it('stays quiet about subagents when no two files share a name', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    mkdir($dir . '/.claude/agents', 0o755, recursive: true);
    file_put_contents($dir . '/.claude/agents/one.md', "---\nname: one\n---\n");
    file_put_contents($dir . '/.claude/agents/two.md', "---\nname: two\n---\n");

    try {
        $tester = new CommandTester(new DoctorCommand(injectedPackages: new InstalledPackages([])));
        $tester->execute(['--working-dir' => $dir]);

        expect($tester->getDisplay())->not->toContain('Subagent name overlaps');
    } finally {
        doctorCleanup($dir);
    }
});

it('reports a subagent resolution failure instead of staying silent', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])->withAllowedVendors(["acme/pack"])');
    $vendorDir = $dir . '/vendor/acme/pack';
    mkdir($vendorDir . '/resources/boost/subagents/nested', 0o755, recursive: true);
    file_put_contents($vendorDir . '/composer.json', json_encode(['name' => 'acme/pack'], JSON_THROW_ON_ERROR));
    // One package, two files, one name — the failure someone runs doctor to
    // understand, so it must not be swallowed.
    file_put_contents($vendorDir . '/resources/boost/subagents/a.md', "---\nname: auditor\n---\nx\n");
    file_put_contents($vendorDir . '/resources/boost/subagents/nested/b.md', "---\nname: auditor\n---\ny\n");

    try {
        $packages = new InstalledPackages(['acme/pack' => new PackageInfo('acme/pack', '1.0.0', $vendorDir)]);
        $tester = new CommandTester(new DoctorCommand(injectedPackages: $packages));
        $tester->execute(['--working-dir' => $dir]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';

        expect($display)->toContain('Could not resolve subagents')
            ->and($display)->toContain('ships two subagents named');
    } finally {
        doctorCleanup($dir);
    }
});

it('reports drifted user-scope copies under the HOME it runs with', function (): void {
    $dir = doctorTempProject('BoostConfig::configure()->withAgents([Agent::CLAUDE_CODE])');
    $package = $dir . '/global/vendor/acme/tool';
    mkdir($package . '/resources/boost/skills/sample', 0o755, recursive: true);
    file_put_contents($package . '/composer.json', json_encode(['name' => 'acme/tool'], JSON_THROW_ON_ERROR));
    file_put_contents($package . '/resources/boost/skills/sample/SKILL.md', "---\nname: sample\ndescription: Sample.\n---\nFirst body.\n");

    try {
        // The HOME the beforeEach hook set, which doctor reads too.
        $home = getenv('HOME');
        expect($home)->toBeString();
        SyncEngine::default()->syncUser($package, homeRoot: is_string($home) ? $home : null);
        file_put_contents($package . '/resources/boost/skills/sample/SKILL.md', "---\nname: sample\ndescription: Sample.\n---\nSecond body.\n");

        $display = runDoctor($dir)['display'];

        expect($display)->toContain('acme/tool')
            ->and($display)->toContain('composer global exec -- boost sync --scope=user --all');
    } finally {
        doctorCleanup($dir);
    }
});
