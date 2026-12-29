<?php declare(strict_types=1);

use SanderMuller\BoostCore\Commands\DoctorCommand;
use SanderMuller\BoostCore\Commands\SyncCommand;
use SanderMuller\BoostCore\Commands\ValidateCommand;
use SanderMuller\BoostCore\Tests\Doubles\LocalConventionsSandbox;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

const ESCAPED_TOKEN = '<!--\boost:conv path="jira.project_key" mode="inline"-->';
const LITERAL_TOKEN = '<!--boost:conv path="jira.project_key" mode="inline"-->';

/**
 * A synced project whose skill, subagent and guideline each document a token.
 */
function sandboxWithEscapedTokens(): LocalConventionsSandbox
{
    $box = new LocalConventionsSandbox();
    $box->writeBoostPhp('[]');
    $box->writeSkill('Write ' . ESCAPED_TOKEN . " in a skill.\n");
    $box->writeSubagent('Write ' . ESCAPED_TOKEN . " in a subagent.\n");
    file_put_contents($box->root . '/.ai/guidelines/rules.md', "# Rules\n\nWrite " . ESCAPED_TOKEN . " in a guideline.\n");
    $box->sync();

    return $box;
}

/**
 * @param  array<string, bool|string>  $options
 * @return array{exit: int, display: string}
 */
function runOnSandbox(Command $command, LocalConventionsSandbox $box, array $options): array
{
    $tester = new CommandTester($command);
    $exit = $tester->execute(['--working-dir' => $box->root, ...$options]);

    return ['exit' => $exit, 'display' => (string) preg_replace('/\s+/', ' ', $tester->getDisplay())];
}

dataset('leak gates', [
    'sync --check' => [static fn (): Command => new SyncCommand(), ['--check' => true]],
    'validate --strict' => [static fn (): Command => new ValidateCommand(), ['--strict' => true]],
]);

it('emits an escaped token as a literal without a warning', function (): void {
    $box = sandboxWithEscapedTokens();

    expect($box->skill())->toContain('Write ' . LITERAL_TOKEN . ' in a skill.')
        ->and($box->subagent())->toContain('Write ' . LITERAL_TOKEN . ' in a subagent.')
        ->and($box->guidance())->toContain('Write ' . LITERAL_TOKEN . ' in a guideline.')
        ->and(LocalConventionsSandbox::warnings($box->sync()))->not->toContain('left raw');
});

it('passes an escaped token', function (Closure $command, array $options): void {
    /** @var Closure(): Command $command */
    /** @var array<string, bool|string> $options */
    $result = runOnSandbox($command(), sandboxWithEscapedTokens(), $options);

    expect($result['display'])->not->toContain('leaked conventions token')
        ->and($result['exit'])->toBe(0);
})->with('leak gates');

it('still fails on the same token when the file is not what a sync writes', function (Closure $command, array $options): void {
    /** @var Closure(): Command $command */
    /** @var array<string, bool|string> $options */
    $box = sandboxWithEscapedTokens();
    file_put_contents($box->root . '/.claude/skills/check/SKILL.md', "---\nname: check\n---\nKey: " . LITERAL_TOKEN . ".\n");

    $result = runOnSandbox($command(), $box, $options);

    expect($result['exit'])->toBe(1)
        ->and($result['display'])->toContain('leaked conventions token at .claude/skills/check/SKILL.md:4')
        ->not->toContain('AGENTS.md:');
})->with('leak gates');

it('still fails on a token in the frontmatter of a synced file', function (Closure $command, array $options): void {
    /** @var Closure(): Command $command */
    /** @var array<string, bool|string> $options */
    $box = sandboxWithEscapedTokens();
    $box->writeSubagent('Write ' . ESCAPED_TOKEN . ".\n", "note: 'Key " . LITERAL_TOKEN . "'\n");
    $box->sync();

    $result = runOnSandbox($command(), $box, $options);

    expect($result['exit'])->toBe(1)
        ->and($result['display'])->toContain('leaked conventions token at .claude/agents/boost/host/reviewer.md:4')
        ->not->toContain('reviewer.md:7');
})->with('leak gates');

it('doctor does not list an escaped token', function (): void {
    expect(runOnSandbox(new DoctorCommand(), sandboxWithEscapedTokens(), [])['display'])
        ->toContain('No leaked conventions tokens');
});
