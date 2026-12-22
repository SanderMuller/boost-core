<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Conventions;

/**
 * The effective conventions: the project's `withConventions([...])` values with
 * the per-developer layers ({@see LocalConventions}) merged over them.
 *
 * Steps, per layer (user file first, then `boost.local.json`):
 *
 *  1. **Filter** against the composed schema. A key path no schema declares is
 *     dropped (silently for the user file, which serves many projects; with a
 *     warning for `boost.local.json`). A declared path that no schema node on
 *     its way marks `"local": true` is dropped with a warning: only slots a
 *     vendor marks as machine-local may differ per developer.
 *  2. **Merge** the kept values over the values so far ({@see LocalConventionsMerger}).
 *  3. **Attribute** validation errors. An error at a slot that had no error
 *     before the layer was added belongs to that layer: it becomes a warning,
 *     and the layer's value at the error's slot root is dropped, so the lower
 *     value applies. An error the layer cannot be narrowed to (no slot, or a
 *     slot outside what the layer holds) drops the whole layer, with a warning.
 *     Errors the project values already had keep their own level and are not
 *     reported here (the caller validates the project values itself).
 *
 * The result never carries an error diagnostic. An error fails
 * `sync --check`, and a local file must not make `--check` differ between a
 * developer machine and CI.
 *
 * @internal
 */
final readonly class EffectiveConventions
{
    public const string SOURCE_PROJECT = 'boost.php';

    public const string SOURCE_USER = 'user';

    public const string SOURCE_PROJECT_LOCAL = 'boost.local.json';

    /** Drop-and-revalidate rounds per layer. When they run out, the rest of the layer is dropped with a warning. */
    private const int MAX_ROUNDS = 32;

    /**
     * @param  array<string, mixed>  $values  the merged values
     * @param  list<Diagnostic>  $diagnostics  filter + attribution warnings (never errors)
     * @param  array<string, mixed>  $user  the user-file values that survived filtering and validation
     * @param  array<string, mixed>  $projectLocal  the `boost.local.json` values that survived filtering and validation
     * @param  array<string, mixed>  $project  the project values
     */
    private function __construct(
        public array $values,
        public array $diagnostics,
        private array $user,
        private array $projectLocal,
        private array $project,
    ) {}

    /**
     * @param  array<string, mixed>  $project  `$config->conventions`
     * @param  array<mixed, mixed>  $composed  {@see ConventionsSchema::compose()} output for the applied schemas
     */
    public static function resolve(array $project, LocalConventions $local, ConventionsSchema $schema, array $composed): self
    {
        if ($local->isEmpty()) {
            return new self($project, [], [], [], $project);
        }

        /** @var list<Diagnostic> $diagnostics */
        $diagnostics = [];
        $values = $project;
        $baseline = self::errorSlots($schema->validate($values));

        $kept = [self::SOURCE_USER => [], self::SOURCE_PROJECT_LOCAL => []];
        foreach ([
            [self::SOURCE_USER, $local->user, $local->userFile, false],
            [self::SOURCE_PROJECT_LOCAL, $local->projectLocal, $local->projectLocalFile, true],
        ] as [$source, $layer, $file, $warnUnknown]) {
            $label = $source === self::SOURCE_USER ? LocalConventions::USER_LABEL : LocalConventionsLoader::PROJECT_FILE;
            $where = $file !== null ? sprintf('%s (%s)', $label, $file) : $label;

            $layer = self::filterNode($layer, $composed, prefix: '', localAncestor: false, where: $where, warnUnknown: $warnUnknown, diagnostics: $diagnostics);
            ['values' => $values, 'layer' => $layer] = self::mergeWithoutIntroducedErrors($values, $layer, $schema, $baseline, $where, $diagnostics);
            $kept[$source] = $layer;
        }

        return new self($values, $diagnostics, $kept[self::SOURCE_USER], $kept[self::SOURCE_PROJECT_LOCAL], $project);
    }

    /**
     * Slot paths a schema marks `"local": true` that have no schema `default`
     * on themselves or an ancestor.
     *
     * @param  array<mixed, mixed>  $composed
     * @return list<string>
     */
    public static function localSlotsWithoutDefault(array $composed): array
    {
        return self::scanLocalDefaults($composed, '', false, false);
    }

    /**
     * @param  array<mixed, mixed>  $node
     * @return list<string>
     */
    private static function scanLocalDefaults(array $node, string $path, bool $inLocal, bool $hasDefault): array
    {
        $inLocal = $inLocal || ($node['local'] ?? false) === true;
        $hasDefault = $hasDefault || array_key_exists('default', $node);

        $props = $node['properties'] ?? null;
        if (! is_array($props) || $props === []) {
            return ($inLocal && ! $hasDefault && $path !== '') ? [$path] : [];
        }

        $out = [];
        foreach ($props as $name => $child) {
            if (! is_string($name) || ! is_array($child)) {
                continue;
            }

            $out = [...$out, ...self::scanLocalDefaults($child, $path === '' ? $name : $path . '.' . $name, $inLocal, $hasDefault)];
        }

        return $out;
    }

    public function sourceOf(string $path): ?string
    {
        if (self::has($this->projectLocal, $path)) {
            return self::SOURCE_PROJECT_LOCAL;
        }

        if (self::has($this->user, $path)) {
            return self::SOURCE_USER;
        }

        return self::has($this->project, $path) ? self::SOURCE_PROJECT : null;
    }

    public function differsFromProject(): bool
    {
        return $this->values !== $this->project;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<mixed, mixed>  $schemaNode
     * @param  list<Diagnostic>  $diagnostics
     * @return array<string, mixed>
     */
    private static function filterNode(array $values, array $schemaNode, string $prefix, bool $localAncestor, string $where, bool $warnUnknown, array &$diagnostics): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $key = (string) $key;
            $path = $prefix === '' ? $key : $prefix . '.' . $key;
            $child = self::childSchema($schemaNode, $key);

            if ($child === null) {
                if ($warnUnknown) {
                    $diagnostics[] = Diagnostic::warning($path, sprintf('unknown slot in %s (not declared by any allowlisted vendor) — ignored', $where));
                }

                continue;
            }

            $isLocal = $localAncestor || ($child !== true && ($child['local'] ?? false) === true);
            if ($isLocal) {
                $out[$key] = $value;

                continue;
            }

            if (is_array($child) && LocalConventionsMerger::isMap($value)) {
                /** @var array<string, mixed> $value */
                $nested = self::filterNode($value, $child, $path, false, $where, $warnUnknown, $diagnostics);
                if ($nested !== []) {
                    $out[$key] = $nested;
                }

                continue;
            }

            $diagnostics[] = Diagnostic::warning($path, sprintf('slot is not marked `"local": true` by its vendor schema, so %s cannot set it — ignored; set it in boost.php', $where));
        }

        return $out;
    }

    /**
     * The schema of a child key: a named property, else an open map's
     * `additionalProperties` schema (true when the map is open but untyped),
     * else null (undeclared).
     *
     * @param  array<mixed, mixed>  $node
     * @return array<mixed, mixed>|true|null
     */
    private static function childSchema(array $node, string $key): array|bool|null
    {
        $props = $node['properties'] ?? null;
        if (is_array($props) && isset($props[$key]) && is_array($props[$key])) {
            return $props[$key];
        }

        // The composed ROOT is `additionalProperties: true`, but an undeclared
        // top-level key is still an unknown slot (ConventionsSchema warns on it).
        $isRoot = isset($node['$schema']);
        $additional = $node['additionalProperties'] ?? null;
        if (is_array($additional)) {
            return $additional;
        }

        return ($additional === true && ! $isRoot) ? true : null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $layer
     * @param  array<string, true>  $baseline  slots the project values already had an error at
     * @param  list<Diagnostic>  $diagnostics
     * @return array{values: array<string, mixed>, layer: array<string, mixed>}
     */
    private static function mergeWithoutIntroducedErrors(array $values, array $layer, ConventionsSchema $schema, array $baseline, string $where, array &$diagnostics): array
    {
        for ($round = 0; $round < self::MAX_ROUNDS && $layer !== []; $round++) {
            $candidate = LocalConventionsMerger::merge($values, $layer);
            $introduced = array_filter(
                $schema->validate($candidate),
                static fn (Diagnostic $d): bool => $d->level === Diagnostic::LEVEL_ERROR && ! isset($baseline[$d->slot ?? '']),
            );

            if ($introduced === []) {
                return ['values' => $candidate, 'layer' => $layer];
            }

            // Collect every root against the layer as this round found it, then
            // drop each once: one bad value can raise several errors, and
            // dropping per error would strip its valid neighbours too.
            $roots = [];
            foreach ($introduced as $error) {
                $diagnostics[] = Diagnostic::warning($error->slot, sprintf('%s: %s — the local value is ignored', $where, $error->message));
                $root = $error->slot === null ? null : self::slotRoot($error->slot, $layer);
                if ($root === null) {
                    $diagnostics[] = Diagnostic::warning($error->slot, sprintf('%s: the error cannot be traced to one of its values — all its values are ignored', $where));

                    return ['values' => $values, 'layer' => []];
                }

                $roots[$root] = true;
            }

            foreach (array_keys($roots) as $root) {
                $layer = self::without($layer, $root);
            }
        }

        if ($layer !== []) {
            $diagnostics[] = Diagnostic::warning(null, sprintf('%s: still invalid after %d rounds — its remaining values are ignored', $where, self::MAX_ROUNDS));
        }

        return ['values' => $values, 'layer' => []];
    }

    /**
     * The path to drop for an error at `$slot`: the first two segments (the
     * slot group and its slot, for example `local.server`), cut back to the
     * group when the layer sets the group itself. Null when the layer holds
     * nothing at that group.
     *
     * @param  array<string, mixed>  $layer
     */
    private static function slotRoot(string $slot, array $layer): ?string
    {
        $segments = array_slice(explode('.', $slot), 0, 2);
        while ($segments !== [] && ! self::has($layer, implode('.', $segments))) {
            array_pop($segments);
        }

        return $segments === [] ? null : implode('.', $segments);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function without(array $values, string $path): array
    {
        $segments = explode('.', $path);
        $head = array_shift($segments);
        if (! array_key_exists($head, $values)) {
            return $values;
        }

        if ($segments === [] || ! is_array($values[$head])) {
            unset($values[$head]);

            return $values;
        }

        /** @var array<string, mixed> $child */
        $child = $values[$head];
        $child = self::without($child, implode('.', $segments));
        if ($child === []) {
            unset($values[$head]);
        } else {
            $values[$head] = $child;
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function has(array $values, string $path): bool
    {
        $node = $values;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return false;
            }

            $node = $node[$segment];
        }

        return true;
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     * @return array<string, true>
     */
    private static function errorSlots(array $diagnostics): array
    {
        $slots = [];
        foreach ($diagnostics as $diagnostic) {
            if ($diagnostic->level === Diagnostic::LEVEL_ERROR) {
                $slots[$diagnostic->slot ?? ''] = true;
            }
        }

        return $slots;
    }
}
