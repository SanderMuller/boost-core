<?php declare(strict_types=1);

use SanderMuller\BoostCore\Conventions\ConventionsSchema;
use SanderMuller\BoostCore\Conventions\Diagnostic;
use SanderMuller\BoostCore\Conventions\EffectiveConventions;
use SanderMuller\BoostCore\Conventions\LocalConventions;
use SanderMuller\BoostCore\Conventions\VendorSchemaSource;

/**
 * @param  array<string, mixed>  $properties
 * @param  array<string, mixed>  $project
 * @param  array<string, mixed>  $projectLocal
 * @param  array<string, mixed>  $user
 */
function resolveEffective(array $properties, array $project, array $projectLocal, array $user = []): EffectiveConventions
{
    $schema = new ConventionsSchema([new VendorSchemaSource('acme/conv', '/fake/conventions-schema.json', ['type' => 'object', 'properties' => $properties])]);

    return EffectiveConventions::resolve($project, new LocalConventions(user: $user, projectLocal: $projectLocal), $schema, $schema->compose());
}

/**
 * @return list<string>
 */
function effectiveWarnings(EffectiveConventions $effective): array
{
    return array_map(static fn (Diagnostic $d): string => ($d->slot ?? '') . ' | ' . $d->message, $effective->diagnostics);
}

/**
 * @return array<string, mixed>
 */
function localServerSchema(): array
{
    return [
        'local' => ['type' => 'object', 'local' => true, 'properties' => [
            'server' => ['type' => 'string'],
            'servers' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]],
        'other' => ['type' => 'object', 'local' => true, 'properties' => ['x' => ['type' => 'string']]],
    ];
}

it('drops only the invalid slot when one value causes several errors', function (): void {
    $effective = resolveEffective(localServerSchema(), [], ['local' => ['servers' => [1, 2], 'server' => 'herd'], 'other' => ['x' => 'ok']]);

    expect($effective->values)->toBe(['local' => ['server' => 'herd'], 'other' => ['x' => 'ok']])
        ->and(array_filter($effective->diagnostics, static fn (Diagnostic $d): bool => $d->isError()))
        ->toBeEmpty();
});

it('keeps other groups when the only value of a group is invalid', function (): void {
    $effective = resolveEffective(localServerSchema(), [], ['local' => ['servers' => [1, 2]], 'other' => ['x' => 'ok']]);

    expect($effective->values)->toBe(['other' => ['x' => 'ok']]);
});

it('keeps a local value that fixes part of an error the project values already had', function (): void {
    $properties = ['local' => ['type' => 'object', 'local' => true, 'required' => ['server', 'port'], 'properties' => [
        'server' => ['type' => 'string'],
        'port' => ['type' => 'integer'],
    ]]];

    $effective = resolveEffective($properties, ['local' => ['port' => 80]], ['local' => ['server' => 'herd']]);
    expect($effective->values)->toBe(['local' => ['port' => 80, 'server' => 'herd']]);

    // Still incomplete after the merge (port missing): the project's own error, not the layer's.
    $partial = resolveEffective($properties, ['local' => []], ['local' => ['server' => 'herd']]);
    expect($partial->values)->toBe(['local' => ['server' => 'herd']]);
});

it('falls back to the user value when the boost.local.json value is invalid', function (): void {
    $effective = resolveEffective(localServerSchema(), [], ['local' => ['server' => 5]], ['local' => ['server' => 'nexus']]);

    expect($effective->values)->toBe(['local' => ['server' => 'nexus']])
        ->and($effective->sourceOf('local.server'))->toBe(EffectiveConventions::SOURCE_USER)
        ->and(implode("\n", effectiveWarnings($effective)))->toContain('boost.local.json');
});

it('names the user file when the user value is invalid, and keeps the boost.local.json value', function (): void {
    $effective = resolveEffective(localServerSchema(), [], ['local' => ['server' => 'herd']], ['local' => ['server' => 5]]);

    expect($effective->values)->toBe(['local' => ['server' => 'herd']])
        ->and($effective->sourceOf('local.server'))->toBe(EffectiveConventions::SOURCE_PROJECT_LOCAL)
        ->and(implode("\n", effectiveWarnings($effective)))->toContain('user conventions file')->not->toContain('boost.local.json:');
});

it('keeps a local leaf and drops its non-local sibling with a warning', function (): void {
    $properties = ['dev' => ['type' => 'object', 'properties' => [
        'server' => ['type' => 'string', 'local' => true],
        'team' => ['type' => 'string'],
    ]]];

    $effective = resolveEffective($properties, ['dev' => ['team' => 'core']], ['dev' => ['server' => 'herd', 'team' => 'mine']]);

    expect($effective->values)->toBe(['dev' => ['team' => 'core', 'server' => 'herd']])
        ->and(effectiveWarnings($effective))->toHaveCount(1)
        ->and(effectiveWarnings($effective)[0])->toStartWith('dev.team | slot is not marked');
});

it('applies the local flag of an open map to its keys', function (): void {
    $properties = [
        'tools' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'local' => true]],
        'shared' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
    ];

    $effective = resolveEffective($properties, [], ['tools' => ['db' => 'mysql'], 'shared' => ['db' => 'mysql']]);

    expect($effective->values)->toBe(['tools' => ['db' => 'mysql']])
        ->and(effectiveWarnings($effective))->toHaveCount(1)
        ->and(effectiveWarnings($effective)[0])->toStartWith('shared.db | slot is not marked');
});

it('drops a scalar set at a local group that must be an object', function (): void {
    $effective = resolveEffective(localServerSchema(), [], ['local' => 'x', 'other' => ['x' => 'ok']]);

    expect($effective->values)->toBe(['other' => ['x' => 'ok']])
        ->and(array_filter($effective->diagnostics, static fn (Diagnostic $d): bool => $d->isError()))
        ->toBeEmpty();
});
