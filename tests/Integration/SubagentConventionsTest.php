<?php declare(strict_types=1);

use SanderMuller\BoostCore\Config\BoostConfigLoader;
use SanderMuller\BoostCore\Conventions\ConventionTokenLeakScanner;
use SanderMuller\BoostCore\Conventions\TokenLeak;
use SanderMuller\BoostCore\Tests\Doubles\LocalConventionsSandbox;

it('writes the project value into a subagent body', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeSubagent('Search <!--boost:conv path="jira.project_key" mode="inline"-->the project<!--boost:conv:end--> only.');

    $result = $box->sync();

    expect($result->hasErrors())->toBeFalse()
        ->and($box->subagent())->toContain('Search ABC only.')->not->toContain('boost:conv')
        // A second sync writes nothing: the manifest has the filled-in content.
        ->and(LocalConventionsSandbox::writesEndingWith($box->sync(), 'reviewer.md'))
        ->toBe(['.claude/agents/boost/host/reviewer.md unchanged']);
});

it('uses the visible default when the project sets no value', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeBoostPhp('[]');
    $box->writeSubagent('Search <!--boost:conv path="jira.project_key" mode="inline"-->the project<!--boost:conv:end--> only.');

    $box->sync();

    expect($box->subagent())->toContain('Search the project only.');
});

it('keeps a per-developer value out of a subagent', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeLocal('{"local": {"server": "herd"}}');
    $box->writeSubagent('Server: <!--boost:conv path="local.server" mode="inline"-->.');

    $box->sync();

    expect($box->skill())->toContain('Server: herd.')
        ->and($box->subagent())->toContain('Server: generic.');
});

it('fails the sync for a token that does not resolve', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeSubagent('Key: <!--boost:conv path="jira.unknown" mode="inline"-->.');

    $result = $box->sync();

    expect($result->hasErrors())->toBeTrue()
        ->and(implode("\n", $result->errors))->toContain('jira.unknown')
        ->and(LocalConventionsSandbox::warnings($result))->toContain('subagent: reviewer:');
});

it('ignores a broken token when no configured agent takes subagents', function (): void {
    $box = new LocalConventionsSandbox();
    $config = $box->root . '/boost.php';
    file_put_contents($config, str_replace('Agent::CLAUDE_CODE', 'Agent::CODEX', (string) file_get_contents($config)));
    $box->writeSubagent('Key: <!--boost:conv path="jira.unknown" mode="inline"-->.');

    expect($box->sync()->hasErrors())->toBeFalse();
});

it('does not drop the tracked conventions block because a subagent uses a token', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeSkill("No tokens.\n");
    file_put_contents($box->root . '/.ai/guidelines/rules.md', "# Rules\n\nNo tokens.\n");
    $box->writeSubagent('Key: <!--boost:conv path="jira.project_key" mode="inline"-->.');

    $box->sync();

    expect($box->subagent())->toContain('Key: ABC.')
        ->and($box->guidance())->toContain('## Project Conventions');
});

it('does not keep the tracked conventions block because of a subagent', function (string $body): void {
    $box = new LocalConventionsSandbox();
    $box->writeSubagent($body);

    $box->sync();

    expect($box->guidance())->not->toContain('## Project Conventions');
})->with([
    'a legacy reference' => ['Key: $.jira.project_key.'],
    'a token that does not resolve' => ['Key: <!--boost:conv path="jira.unknown" mode="inline"-->.'],
]);

it('gives the same result under --check', function (): void {
    $box = new LocalConventionsSandbox();
    $box->writeSubagent('Key: <!--boost:conv path="jira.project_key" mode="inline"-->.');
    $box->sync();

    expect(LocalConventionsSandbox::writesEndingWith($box->sync(check: true), 'reviewer.md'))
        ->toBe(['.claude/agents/boost/host/reviewer.md unchanged']);

    $box->writeSubagent('Key: <!--boost:conv path="jira.unknown" mode="inline"-->.');

    expect(implode("\n", $box->sync(check: true)->errors))->toContain('jira.unknown');
});

it('leaves the frontmatter as written, and the leak scan reports a token in it', function (): void {
    $box = new LocalConventionsSandbox();
    $token = '<!--boost:conv path="jira.project_key" mode="inline"-->';
    $box->writeSubagent("Key: {$token}.", "tools: Read, Grep\nnote: 'Key {$token}'\n");

    $result = $box->sync();
    $config = (new BoostConfigLoader())->load($box->root);
    $leaks = ConventionTokenLeakScanner::fromConfig($box->packages(), $config)->scanEmitted($box->root, $config);

    expect($result->hasErrors())->toBeFalse()
        ->and($box->subagent())->toContain('Read, Grep')->toContain("Key {$token}")->toContain('Key: ABC.')
        ->and(array_map(static fn (TokenLeak $leak): string => $leak->relativePath, $leaks))
        ->toBe(['.claude/agents/boost/host/reviewer.md']);
});
