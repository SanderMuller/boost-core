<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Conventions;

use stdClass;

/**
 * Converts decoded local-conventions JSON to PHP arrays and merges a layer over
 * a lower one.
 *
 * Merge rule: two maps merge key by key, recursively. Anything else in the
 * upper layer — a list, a scalar, null — replaces the lower value whole. A list
 * is never merged by index (which `array_replace_recursive` would do, so a
 * shorter local list would keep the tail of the project list).
 *
 * An empty JSON object carries no values, so {@see fromJson()} drops it: it is
 * a no-op in a merge. An empty JSON list stays `[]` and replaces the lower list.
 *
 * Limit: a JSON object whose keys are exactly `"0"`, `"1"`, … becomes a PHP
 * list and is treated as one.
 *
 * @internal
 */
final class LocalConventionsMerger
{
    /**
     * @return array<string, mixed>
     */
    public static function fromJson(stdClass $object): array
    {
        $out = [];
        foreach (get_object_vars($object) as $key => $value) {
            if ($value instanceof stdClass) {
                $converted = self::fromJson($value);
                if ($converted === []) {
                    continue;
                }

                $out[(string) $key] = $converted;

                continue;
            }

            $out[(string) $key] = is_array($value) ? self::listFromJson($value) : $value;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $lower
     * @param  array<string, mixed>  $upper
     * @return array<string, mixed>
     */
    public static function merge(array $lower, array $upper): array
    {
        foreach ($upper as $key => $value) {
            $existing = $lower[$key] ?? null;
            if (self::isMap($value) && self::isMap($existing)) {
                /** @var array<string, mixed> $existing */
                /** @var array<string, mixed> $value */
                $lower[$key] = self::merge($existing, $value);

                continue;
            }

            $lower[$key] = $value;
        }

        return $lower;
    }

    /**
     * An empty array is a list: maps never reach the merge empty (see {@see fromJson()}).
     */
    public static function isMap(mixed $value): bool
    {
        return is_array($value) && ! array_is_list($value);
    }

    /**
     * @param  array<mixed>  $list
     * @return list<mixed>
     */
    private static function listFromJson(array $list): array
    {
        $out = [];
        foreach ($list as $item) {
            if ($item instanceof stdClass) {
                $out[] = self::fromJson($item);

                continue;
            }

            $out[] = is_array($item) ? self::listFromJson($item) : $item;
        }

        return $out;
    }
}
