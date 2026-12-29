<?php declare(strict_types=1);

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

it('does not let a subagent decide whether the tracked conventions block stays', function (): void {
    $without = new LocalConventionsSandbox();
    $without->sync();

    $with = new LocalConventionsSandbox();
    $with->writeSubagent('See the Project Conventions section. Key: <!--boost:conv path="jira.project_key" mode="inline"-->.');
    $with->sync();

    expect($with->guidance())->toBe($without->guidance());
});
