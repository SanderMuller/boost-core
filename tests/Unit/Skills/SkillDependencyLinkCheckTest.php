<?php declare(strict_types=1);

use SanderMuller\BoostCore\Conventions\Diagnostic;
use SanderMuller\BoostCore\Skills\Skill;
use SanderMuller\BoostCore\Skills\SkillAsset;
use SanderMuller\BoostCore\Skills\SkillDependencyLinkCheck;

/**
 * @param  list<string>  $requires
 * @param  list<SkillAsset>  $assets
 */
function linkSkill(string $name, string $body = 'body', array $requires = [], array $assets = [], ?string $vendor = 'acme/pack'): Skill
{
    return new Skill(
        name: $name,
        description: null,
        frontmatter: [],
        body: $body,
        sourcePath: '/src/' . $name,
        sourceVendor: $vendor,
        assets: $assets,
        requires: $requires,
    );
}

/**
 * @param  list<Diagnostic>  $diagnostics
 * @return list<string>
 */
function linkMessages(array $diagnostics): array
{
    return array_values(array_map(static fn (Diagnostic $d): string => $d->message, $diagnostics));
}

it('warns when a host copy that satisfies a dependency lacks a file the dependent links to', function (): void {
    $diagnostics = SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', 'Read ../dep/references/x.md and run `node ../dep/scripts/run.mjs`.', requires: ['dep']),
        linkSkill('dep', vendor: null),
    ]);

    expect($diagnostics)->toHaveCount(1)
        ->and($diagnostics[0]->level)->toBe(Diagnostic::LEVEL_WARNING)
        ->and($diagnostics[0]->message)
        ->toContain('`dependent`')
        ->toContain('`dep`')
        ->toContain('host copy in `.ai/skills/`')
        ->toContain('`references/x.md`')
        ->toContain('`scripts/run.mjs`');
});

it('checks a link inside underscore emphasis', function (): void {
    $messages = linkMessages(SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', 'See _../dep/references/x.md_ first.', requires: ['dep']),
        linkSkill('dep', vendor: null),
    ]));

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('`references/x.md`.');
});

it('checks a dependency whose name has an underscore or capitals', function (): void {
    $messages = linkMessages(SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', 'See ../My_dep/references/x.md', requires: ['My_dep']),
        linkSkill('My_dep', vendor: null),
    ]));

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('`references/x.md`');
});

it('names the vendor when another provider satisfies the dependency', function (): void {
    $messages = linkMessages(SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', 'See ../dep/references/x.md', requires: ['dep']),
        linkSkill('dep', vendor: 'other/pack'),
    ]));

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('copy from `other/pack`');
});

it('is silent when the shipped dependency has every linked file', function (): void {
    $diagnostics = SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', 'See ../dep/references/x.md, ../dep/SKILL.md#step-2, ../dep/ and ../dep/scripts/.', requires: ['dep']),
        linkSkill('dep', assets: [
            new SkillAsset('references/x.md', 'x'),
            new SkillAsset('scripts/run.mjs', 'x'),
        ], vendor: null),
    ]);

    expect($diagnostics)
        ->toBeEmpty();
});

it('does not warn on emphasis, table pipes or globs around a link to an existing file', function (): void {
    $diagnostics = SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', "**../dep/references/x.md** and *../dep/references/x.md* and _../dep/references/x.md_\n| ../dep/references/x.md|\nRun ../dep/scripts/*.mjs or ../dep/scripts/{a,b}.mjs", requires: ['dep']),
        linkSkill('dep', assets: [
            new SkillAsset('references/x.md', 'x'),
            new SkillAsset('scripts/a.mjs', 'x'),
        ], vendor: null),
    ]);

    expect($diagnostics)->toBeEmpty();
});

it('resolves links in a nested asset relative to that asset', function (): void {
    $messages = linkMessages(SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', requires: ['dep', 'scripts'], assets: [
            new SkillAsset('references/guide.md', 'Run ../scripts/own.sh, then read ../../dep/references/x.md.'),
            new SkillAsset('scripts/own.sh', 'echo'),
        ]),
        linkSkill('dep', vendor: null),
        linkSkill('scripts', vendor: null),
    ]));

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('`references/x.md`')
        ->not->toContain('own.sh');
});

it('ignores links into skills the dependent does not require', function (): void {
    $diagnostics = SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', 'See ../other/references/x.md', requires: ['dep']),
        linkSkill('dep', vendor: null),
        linkSkill('other', vendor: null),
    ]);

    expect($diagnostics)
        ->toBeEmpty();
});

it('ignores a required dependency that does not ship — the resolver already warns about it', function (): void {
    $diagnostics = SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', 'See ../dep/references/x.md', requires: ['dep']),
    ]);

    expect($diagnostics)
        ->toBeEmpty();
});

it('does not scan non-markdown assets', function (): void {
    $diagnostics = SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', requires: ['dep'], assets: [
            new SkillAsset('scripts/run.sh', 'cat ../../dep/references/x.md'),
        ]),
        linkSkill('dep', vendor: null),
    ]);

    expect($diagnostics)
        ->toBeEmpty();
});

it('does not warn on Markdown links, code spans, quotes or angle brackets around an existing file', function (): void {
    $diagnostics = SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', "[x](../dep/references/x.md), `node ../dep/scripts/run.mjs`, \"../dep/references/x.md\", '../dep/references/x.md', <../dep/references/x.md>, [../dep/references/x.md]", requires: ['dep']),
        linkSkill('dep', assets: [
            new SkillAsset('references/x.md', 'x'),
            new SkillAsset('scripts/run.mjs', 'x'),
        ], vendor: null),
    ]);

    expect($diagnostics)->toBeEmpty();
});

it('warns on a dead link in glob or emphasis form, a missing directory, and a path that is only a prefix of an asset', function (): void {
    $messages = linkMessages(SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', 'Run ../dep/scripts/*.mjs, read **../dep/references/y.md**, see ../dep/missing/ and ../dep/references/x', requires: ['dep']),
        linkSkill('dep', assets: [new SkillAsset('references/x.md', 'x')], vendor: null),
    ]));

    expect($messages)->toHaveCount(1)
        ->and($messages[0])->toContain('does not have: `scripts/`, `references/y.md`, `missing/`, `references/x`.');
});

it('ignores a link that climbs past the skills dir or starts inside another path', function (): void {
    $diagnostics = SkillDependencyLinkCheck::diagnostics([
        linkSkill('dependent', 'See ../../dep/references/x.md and a/../dep/references/x.md', requires: ['dep']),
        linkSkill('dep', vendor: null),
    ]);

    expect($diagnostics)->toBeEmpty();
});
