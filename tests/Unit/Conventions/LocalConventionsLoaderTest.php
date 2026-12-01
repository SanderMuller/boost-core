<?php declare(strict_types=1);

use SanderMuller\BoostCore\Conventions\Diagnostic;
use SanderMuller\BoostCore\Conventions\LocalConventionsLoader;
use SanderMuller\BoostCore\Conventions\LocalConventionsMerger;
use SanderMuller\BoostCore\Tests\Doubles\LocalConventionsSandbox;

it('returns an empty layer when neither file exists', function (): void {
    $box = new LocalConventionsSandbox();
    $local = (new LocalConventionsLoader())->load($box->root . '/boost.php');

    expect($local->isEmpty())->toBeTrue()
        ->and($local->diagnostics)
        ->toBeEmpty()
        ->and($local->loadedFiles())
        ->toBeEmpty();
});

it('reads the user file alone', function (): void {
    $box = new LocalConventionsSandbox();
    $userFile = $box->xdg . '/boost/conventions.json';
    file_put_contents($userFile, '{"local": {"server": "nexus"}}');

    $local = (new LocalConventionsLoader())->load($box->root . '/boost.php');

    expect($local->user)->toBe(['local' => ['server' => 'nexus']])
        ->and($local->projectLocal)
        ->toBeEmpty()
        ->and($local->loadedFiles())->toBe([$userFile]);
});

it('reads boost.local.json next to a root boost.php', function (): void {
    $box = new LocalConventionsSandbox();
    file_put_contents($box->root . '/boost.local.json', '{"local": {"server": "herd"}}');

    $local = (new LocalConventionsLoader())->load($box->root . '/boost.php');

    expect($local->projectLocal)->toBe(['local' => ['server' => 'herd']])
        ->and($local->projectLocalFile)->toBe($box->root . '/boost.local.json');
});

it('reads boost.local.json from .config/ when boost.php lives there', function (): void {
    $box = new LocalConventionsSandbox();
    mkdir($box->root . '/.config');
    file_put_contents($box->root . '/.config/boost.local.json', '{"local": {"server": "valet"}}');
    file_put_contents($box->root . '/boost.local.json', '{"local": {"server": "wrong"}}');

    $local = (new LocalConventionsLoader())->load($box->root . '/.config/boost.php');

    expect($local->projectLocal)->toBe(['local' => ['server' => 'valet']]);
});

it('reads boost.local.json next to an explicit --config path', function (): void {
    $box = new LocalConventionsSandbox();
    mkdir($box->root . '/custom');
    file_put_contents($box->root . '/custom/boost.local.json', '{"local": {"server": "sail"}}');

    $local = (new LocalConventionsLoader())->load($box->root . '/custom/my-boost.php');

    expect($local->projectLocal)->toBe(['local' => ['server' => 'sail']]);
});

it('reads both files', function (): void {
    $box = new LocalConventionsSandbox();
    $userFile = $box->xdg . '/boost/conventions.json';
    file_put_contents($userFile, '{"local": {"server": "nexus"}}');
    file_put_contents($box->root . '/boost.local.json', '{"local": {"server": "herd"}}');

    $local = (new LocalConventionsLoader())->load($box->root . '/boost.php');

    expect($local->user)->toBe(['local' => ['server' => 'nexus']])
        ->and($local->projectLocal)->toBe(['local' => ['server' => 'herd']])
        ->and($local->loadedFiles())->toBe([$userFile, $box->root . '/boost.local.json']);
});

it('skips a file that is not valid JSON with one warning', function (): void {
    $box = new LocalConventionsSandbox();
    file_put_contents($box->root . '/boost.local.json', '{"local": ');

    $local = (new LocalConventionsLoader())->load($box->root . '/boost.php');

    expect($local->isEmpty())->toBeTrue()
        ->and($local->projectLocalFile)->toBeNull()
        ->and($local->diagnostics)->toHaveCount(1)
        ->and($local->diagnostics[0]->level)->toBe(Diagnostic::LEVEL_WARNING)
        ->and($local->diagnostics[0]->message)->toContain('not valid JSON');
});

it('skips a file whose top level is not an object', function (string $json): void {
    $box = new LocalConventionsSandbox();
    $userFile = $box->xdg . '/boost/conventions.json';
    file_put_contents($userFile, $json);

    $local = (new LocalConventionsLoader())->load($box->root . '/boost.php');

    expect($local->isEmpty())->toBeTrue()
        ->and($local->diagnostics)->toHaveCount(1)
        ->and($local->diagnostics[0]->message)->toContain('JSON object at the top level');
})->with([
    'list' => ['["a"]'],
    'empty list' => ['[]'],
    'scalar' => ['"nexus"'],
    'null' => ['null'],
]);

it('skips an unreadable file with one warning', function (): void {
    $box = new LocalConventionsSandbox();
    file_put_contents($box->root . '/boost.local.json', '{"local": {"server": "x"}}');
    chmod($box->root . '/boost.local.json', 0o000);

    $local = (new LocalConventionsLoader())->load($box->root . '/boost.php');
    chmod($box->root . '/boost.local.json', 0o644);

    expect($local->isEmpty())->toBeTrue()
        ->and($local->diagnostics)->toHaveCount(1)
        ->and($local->diagnostics[0]->message)->toContain('could not be read');
})->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root ignores file permissions');

it('warns when the path holds a directory instead of a file', function (): void {
    $box = new LocalConventionsSandbox();
    mkdir($box->root . '/boost.local.json');

    $local = (new LocalConventionsLoader())->load($box->root . '/boost.php');

    expect($local->isEmpty())->toBeTrue()
        ->and($local->diagnostics)->toHaveCount(1)
        ->and($local->diagnostics[0]->message)->toContain('is not a regular file');
});

it('ignores a relative XDG_CONFIG_HOME', function (): void {
    withHomeEnv(['XDG_CONFIG_HOME' => 'relative/config', 'HOME' => '/h'], static function (): void {
        expect(LocalConventionsLoader::userFilePath())->toBe('/h/.config/boost/conventions.json');
    });
});

it('strips schema-version with a warning and keeps the other values', function (): void {
    $box = new LocalConventionsSandbox();
    file_put_contents($box->root . '/boost.local.json', '{"schema-version": 2, "local": {"server": "herd"}}');

    $local = (new LocalConventionsLoader())->load($box->root . '/boost.php');

    expect($local->projectLocal)->toBe(['local' => ['server' => 'herd']])
        ->and($local->diagnostics)->toHaveCount(1)
        ->and($local->diagnostics[0]->slot)->toBe('schema-version');
});

/**
 * Run `$callback` with the home-directory variables set as given (null = unset),
 * then restore them.
 *
 * @param  array<'XDG_CONFIG_HOME'|'HOME'|'USERPROFILE', ?string>  $vars
 */
function withHomeEnv(array $vars, Closure $callback): void
{
    $backup = [];
    foreach (['XDG_CONFIG_HOME', 'HOME', 'USERPROFILE'] as $name) {
        $backup[$name] = getenv($name);
        $value = $vars[$name] ?? null;
        putenv($value === null ? $name : $name . '=' . $value);
    }

    try {
        $callback();
    } finally {
        foreach ($backup as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }
}

it('resolves the user file from XDG_CONFIG_HOME, then HOME, then USERPROFILE', function (): void {
    withHomeEnv(['XDG_CONFIG_HOME' => '/x/config', 'HOME' => '/h', 'USERPROFILE' => '/u'], static function (): void {
        expect(LocalConventionsLoader::userFilePath())->toBe('/x/config/boost/conventions.json');
    });
    withHomeEnv(['HOME' => '/h', 'USERPROFILE' => '/u'], static function (): void {
        expect(LocalConventionsLoader::userFilePath())->toBe('/h/.config/boost/conventions.json');
    });
    withHomeEnv(['USERPROFILE' => '/u'], static function (): void {
        expect(LocalConventionsLoader::userFilePath())->toBe('/u/.config/boost/conventions.json');
    });
});

it('skips the user layer silently when no home directory is known', function (): void {
    $box = new LocalConventionsSandbox();
    withHomeEnv([], static function () use ($box): void {
        expect(LocalConventionsLoader::userFilePath())->toBeNull();

        $local = (new LocalConventionsLoader())->load($box->root . '/boost.php');

        expect($local->isEmpty())->toBeTrue()
            ->and($local->diagnostics)
            ->toBeEmpty();
    });
});

it('replaces a lower list whole instead of merging by index', function (): void {
    $lower = ['local' => ['servers' => ['nexus', 'herd', 'valet']]];
    $upper = ['local' => ['servers' => ['sail']]];

    expect(LocalConventionsMerger::merge($lower, $upper))->toBe(['local' => ['servers' => ['sail']]]);
});

it('merges maps key by key and replaces scalars', function (): void {
    $lower = ['local' => ['server' => 'nexus', 'notes' => 'a'], 'other' => 1];
    $upper = ['local' => ['server' => 'herd']];

    expect(LocalConventionsMerger::merge($lower, $upper))->toBe(['local' => ['server' => 'herd', 'notes' => 'a'], 'other' => 1]);
});

it('treats an empty object as a no-op and an empty list as a replacement', function (): void {
    $lower = ['local' => ['server' => 'nexus', 'servers' => ['nexus', 'herd']]];
    $upper = LocalConventionsMerger::fromJson(json_decode('{"local": {"servers": [], "extra": {}}, "empty": {}}', false, 512, JSON_THROW_ON_ERROR));

    expect($upper)->toBe(['local' => ['servers' => []]])
        ->and(LocalConventionsMerger::merge($lower, $upper))->toBe(['local' => ['server' => 'nexus', 'servers' => []]]);
});

it('keeps objects inside lists as maps', function (): void {
    $values = LocalConventionsMerger::fromJson(json_decode('{"local": {"servers": [{"name": "nexus", "detect": "nexus site info"}]}}', false, 512, JSON_THROW_ON_ERROR));

    expect($values)->toBe(['local' => ['servers' => [['name' => 'nexus', 'detect' => 'nexus site info']]]]);
});
