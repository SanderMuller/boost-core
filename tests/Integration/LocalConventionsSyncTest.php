<?php declare(strict_types=1);

use SanderMuller\BoostCore\Commands\DoctorCommand;
use SanderMuller\BoostCore\Commands\WhereCommand;
use SanderMuller\BoostCore\Sync\WriteAction;
use SanderMuller\BoostCore\Tests\Doubles\LocalConventionsSandbox;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Per-developer conventions layer (user file + boost.local.json): local values
 * reach the gitignored skill output only; tracked guidance never changes.
 */
it('uses the project values and schema defaults when no local file exists', function (): void {
    $box = new LocalConventionsSandbox();

    $result = $box->sync();

    expect($result->hasErrors())->toBeFalse()
        ->and($box->skill())->toContain('Server: generic.')->toContain('Key: ABC.')
        ->and($box->guidance())->toContain('Guideline server: generic.');
});

it('writes a boost.local.json value into the skill but never into the tracked guidance file', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeLocal('{"local": {"server": "herd"}}');

    $result = $box->sync();

    expect($result->hasErrors())->toBeFalse()
        ->and(LocalConventionsSandbox::errors($result))
        ->toBeEmpty()
        ->and($box->skill())->toContain('Server: herd.')
        ->and($box->guidance())->toContain('Guideline server: generic.')->not->toContain('herd');
});

it('applies the user file, and lets boost.local.json win over it', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeUser('{"local": {"server": "nexus"}}');

    $box->sync();

    expect($box->skill())->toContain('Server: nexus.');

    $box->writeLocal('{"local": {"server": "herd"}}');
    $box->sync();

    expect($box->skill())->toContain('Server: herd.');
});

it('ignores a local value for a slot not marked local, with a warning', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeLocal('{"jira": {"project_key": "XYZ"}}');

    $result = $box->sync();

    expect($box->skill())->toContain('Key: ABC.')
        ->and(LocalConventionsSandbox::warnings($result))->toContain('jira.project_key | slot is not marked `"local": true`');
});

it('ignores an undeclared slot silently in the user file and with a warning in boost.local.json', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeUser('{"other_vendor": {"x": 1}, "local": {"server": "nexus"}}');

    $silent = $box->sync();
    expect(LocalConventionsSandbox::warnings($silent))->not->toContain('other_vendor')
        ->and($box->skill())->toContain('Server: nexus.');

    $box->writeLocal('{"other_vendor": {"x": 1}}');
    $warned = $box->sync();
    expect(LocalConventionsSandbox::warnings($warned))->toContain('other_vendor | unknown slot in boost.local.json');
});

it('drops an invalid local value with a warning, never an error', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeLocal('{"local": {"server": 5}}');

    $result = $box->sync();
    $check = $box->sync(check: true);

    expect($result->hasErrors())->toBeFalse()
        ->and(LocalConventionsSandbox::errors($result))
        ->toBeEmpty()
        ->and(LocalConventionsSandbox::errors($check))
        ->toBeEmpty()
        ->and($box->skill())->toContain('Server: generic.')
        ->and(LocalConventionsSandbox::warnings($result))->toContain('the local value is ignored');
});

it('skips a broken local file with a warning and still syncs', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeLocal('{"local": ');

    $result = $box->sync();

    expect($result->hasErrors())->toBeFalse()
        ->and($box->skill())->toContain('Server: generic.')
        ->and(LocalConventionsSandbox::warnings($result))->toContain('is not valid JSON');
});

it('ignores the local layer with one warning when boost does not manage .gitignore', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeBoostPhp(extra: '->withGitignoreManagement(false)');
    $box->writeLocal('{"local": {"server": "herd"}}');

    $result = $box->sync();

    expect($box->skill())->toContain('Server: generic.')
        ->and(substr_count(LocalConventionsSandbox::warnings($result), 'per-developer conventions'))->toBe(1);
});

it('ignores the local layer when BOOST_SKIP_GITIGNORE is set', function (): void {
    $box = new LocalConventionsSandbox();
    putenv('BOOST_SKIP_GITIGNORE=1');
    $box->writeLocal('{"local": {"server": "herd"}}');

    $result = $box->sync();

    expect($box->skill())->toContain('Server: generic.')
        ->and(substr_count(LocalConventionsSandbox::warnings($result), 'per-developer conventions'))->toBe(1);
});

it('applies a user file when the project declares no conventions, without changing the guidance', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeBoostPhp(conventions: '[]');
    $box->sync();

    $withoutUser = $box->guidance();

    $box->writeUser('{"local": {"server": "nexus"}}');
    $result = $box->sync();

    expect($result->hasErrors())->toBeFalse()
        ->and($box->skill())->toContain('Server: nexus.')
        ->and($box->guidance())->toBe($withoutUser);
});

it('reads boost.local.json from .config/ when boost.php lives there', function (): void {
    $box = new LocalConventionsSandbox();
    $box->moveBoostPhpTo('.config');
    $box->writeLocal('{"local": {"server": "valet"}}', '.config');

    $box->sync();

    expect($box->skill())->toContain('Server: valet.');
});

it('gives sync --check the same result for tracked files with and without a local file', function (): void {
    $box = new LocalConventionsSandbox();
    $box->sync();

    $local = $box->writeLocal('{"local": {"server": "herd"}}');
    $withLocal = $box->sync(check: true);
    unlink($local);
    $withoutLocal = $box->sync(check: true);

    expect(LocalConventionsSandbox::trackedWrites($withLocal))->toBe(LocalConventionsSandbox::trackedWrites($withoutLocal))
        ->and(LocalConventionsSandbox::errors($withLocal))->toBe(LocalConventionsSandbox::errors($withoutLocal))
        ->and(LocalConventionsSandbox::writesEndingWith($withLocal, '.claude/skills/check/SKILL.md'))->toBe(['.claude/skills/check/SKILL.md ' . WriteAction::WOULD_WRITE->value]);
});

it('keeps the block decision on project values when a slot is set only locally', function (): void {
    // `local.port` has no default and its token no fallback: without a local
    // value the project-view render errors, which keeps the block. A local value
    // must not flip that decision, or the tracked guidance would differ.
    $box = new LocalConventionsSandbox();
    $box->writeSkill("Port: <!--boost:conv path=\"local.port\" mode=\"inline\"-->.\n");

    $box->sync();

    $withoutLocal = $box->guidance();
    expect($withoutLocal)->toContain('## Project Conventions');

    $box->writeLocal('{"local": {"port": 8080}}');
    $box->sync();

    expect($box->guidance())->toBe($withoutLocal)
        ->and($box->skill())->toContain('Port: 8080.');
});

it('lists boost.local.json in the managed .gitignore block, also before the file exists', function (): void {
    $box = new LocalConventionsSandbox();

    $box->sync();

    expect($box->gitignore())->toContain("\n/boost.local.json\n");
});

it('lists .config/boost.local.json when boost.php lives in .config/', function (): void {
    $box = new LocalConventionsSandbox();
    $box->moveBoostPhpTo('.config');

    $box->sync();

    expect($box->gitignore())->toContain("\n/.config/boost.local.json\n");
});

it("never deletes the developer's boost.local.json", function (string $dir): void {
    $box = new LocalConventionsSandbox();
    if ($dir !== '') {
        $box->moveBoostPhpTo($dir);
    }

    $local = $box->writeLocal('{"local": {"server": "herd"}}', $dir);

    $box->sync();
    $box->sync();

    $check = $box->sync(check: true);
    expect($local)->toBeFile()
        ->and(LocalConventionsSandbox::writesEndingWith($check, 'boost.local.json'))
        ->toBeEmpty();

    // Drop an agent: its directories become stale and are reaped; the local file stays.
    $box->writeBoostPhp(extra: '->withAgents([Agent::CODEX])', dir: $dir);
    $box->sync();
    $box->sync();

    expect($local)->toBeFile()
        ->and((string) file_get_contents($local))->toBe('{"local": {"server": "herd"}}');
})->with([
    'root layout' => [''],
    '.config layout' => ['.config'],
]);

it('keeps boost.local.json on the first sync of a fresh clone (committed .gitignore, no manifest yet)', function (): void {
    $box = new LocalConventionsSandbox();
    $box->sync();
    cleanupTestDir($box->root . '/.boost');
    cleanupTestDir($box->root . '/.claude');
    expect($box->gitignore())->toContain('/boost.local.json');

    $local = $box->writeLocal('{"local": {"server": "herd"}}');
    $result = $box->sync();

    expect($local)->toBeFile()
        ->and(LocalConventionsSandbox::writesEndingWith($result, 'boost.local.json'))
        ->toBeEmpty()
        ->and($box->skill())->toContain('Server: herd.');
});

it('shows the source layer in boost where --conventions --json, and the loaded files in doctor', function (): void {
    $box = new LocalConventionsSandbox();
    $userFile = $box->writeUser('{"local": {"port": 9000}}');
    $localFile = $box->writeLocal('{"local": {"server": "herd"}}');

    $where = new CommandTester(new WhereCommand($box->packages()));
    $where->execute(['--working-dir' => $box->root, '--conventions' => true, '--json' => true]);
    /** @var list<array{path: string, provenance: string, value: mixed, source: ?string}> $rows */
    $rows = json_decode($where->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
    $byPath = array_column($rows, null, 'path');

    expect($byPath['local.server']['value'])->toBe('herd')
        ->and($byPath['local.server']['source'])->toBe('boost.local.json')
        ->and($byPath['local.port']['value'])->toBe(9000)
        ->and($byPath['local.port']['source'])->toBe('user')
        ->and($byPath['jira.project_key']['source'])->toBe('boost.php');

    $doctor = new CommandTester(new DoctorCommand(injectedPackages: $box->packages()));
    $doctor->execute(['--working-dir' => $box->root, '--check-conventions' => true]);

    expect($doctor->getDisplay())->toContain('per-developer conventions loaded from ' . $localFile)
        ->toContain('per-developer conventions loaded from ' . $userFile);
});

it('never deletes boost.local.json when its .gitignore line leaves the managed block', function (Closure $change): void {
    $box = new LocalConventionsSandbox();
    $local = $box->writeLocal('{"local": {"server": "herd"}}');
    $box->sync();
    $box->sync();

    expect($box->gitignore())->toContain("\n/boost.local.json\n");

    $change($box);
    $box->sync();
    $box->sync();

    expect($local)->toBeFile()
        ->and((string) file_get_contents($local))->toBe('{"local": {"server": "herd"}}');
})->with([
    'no agents' => [static fn (LocalConventionsSandbox $box) => $box->writeBoostPhp(extra: '->withAgents([])')],
    'gitignore management off' => [static fn (LocalConventionsSandbox $box) => $box->writeBoostPhp(extra: '->withGitignoreManagement(false)')],
    'boost.php moved to .config/' => [static fn (LocalConventionsSandbox $box) => $box->moveBoostPhpTo('.config')],
]);

it('writes the project-view skill when a local value breaks a token, even if it fixes another', function (): void {
    // Project view: `local.port` errors (no default, no fallback), `local.opts` uses its fallback.
    // Effective view: `local.port` resolves, but a map in `local.opts` cannot render inline.
    // Same error COUNT, different errors: the local layer must not ship its new error.
    $box = new LocalConventionsSandbox();
    $box->writeSkill("Port: <!--boost:conv path=\"local.port\" mode=\"inline\"-->.\nOpts: <!--boost:conv path=\"local.opts\" mode=\"inline\" fallback=\"none\"-->.\n");
    $box->writeLocal('{"local": {"port": 8080, "opts": {"a": 1}}}');

    $result = $box->sync();

    expect($box->skill())->toContain('Opts: none.')->not->toContain('Port: 8080.')
        ->and(LocalConventionsSandbox::warnings($result))->toContain('a per-developer conventions value made a token fail to render');
});

it('reports no error when only a local value breaks a token', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeSkill("Opts: <!--boost:conv path=\"local.opts\" mode=\"inline\" fallback=\"none\"-->.\n");
    $box->writeLocal('{"local": {"opts": {"a": 1}}}');

    $result = $box->sync();
    $check = $box->sync(check: true);

    expect($result->hasErrors())->toBeFalse()
        ->and($check->hasErrors())->toBeFalse()
        ->and(LocalConventionsSandbox::errors($check))
        ->toBeEmpty()
        ->and($box->skill())->toContain('Opts: none.');
});

it('shows project values in boost where when boost does not manage .gitignore', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeBoostPhp(extra: '->withGitignoreManagement(false)');
    $box->writeLocal('{"local": {"server": "herd"}}');

    $where = new CommandTester(new WhereCommand($box->packages()));
    $where->execute(['--working-dir' => $box->root, '--conventions' => true, '--json' => true]);
    /** @var list<array{path: string, provenance: string, value: mixed, source: ?string}> $rows */
    $rows = json_decode($where->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
    $byPath = array_column($rows, null, 'path');

    expect($byPath['local.server']['value'])->toBe('generic')
        ->and($byPath['local.server']['source'])->toBeNull();
});
