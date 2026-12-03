<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Skills;

/**
 * @internal
 */
final class GuidelineResolver
{
    /**
     * @param  iterable<Guideline>  $host
     * @param  array<string, iterable<Guideline>>  $vendors  Already tag-filtered
     *   by the caller — only tag-eligible vendor guidelines reach here, so a
     *   host guideline shadowing a tag-FILTERED-OUT vendor copy is never
     *   recorded (the filtered copy isn't in this map). That satisfies the
     *   shadow tag-eligibility rule by construction.
     * @param  list<array{guideline: string, shadowedVendor: string}>  $shadows
     *   Out-param: each host-vs-vendor shadow event, so callers can surface the
     *   silent override in `boost where` / `boost sync` output.
     * @return list<Guideline>
     *
     * @throws DuplicateGuidelineNameException  When one vendor ships two guidelines
     *   with the same name and `$force` is false. With `$force` the first one wins.
     */
    public function resolve(iterable $host, array $vendors, bool $force = false, array &$shadows = []): array
    {
        $hostResolved = [];
        $vendorResolved = [];

        foreach ($host as $guideline) {
            $hostResolved[$guideline->name] = $guideline;
        }

        foreach ($vendors as $vendor => $vendorGuidelines) {
            foreach ($vendorGuidelines as $guideline) {
                $name = $guideline->name;

                if (isset($hostResolved[$name])) {
                    $shadows[] = ['guideline' => $name, 'shadowedVendor' => (string) $vendor];

                    continue;
                }

                // Unlike a skill name, a guideline name never becomes a file
                // path (the targets only join the bodies), so only a duplicate
                // inside one vendor collides.
                $key = $vendor . ':' . $name;

                if (! isset($vendorResolved[$key])) {
                    $vendorResolved[$key] = $guideline;
                } elseif (! $force) {
                    throw new DuplicateGuidelineNameException(
                        name: $name,
                        vendor: (string) $vendor,
                        paths: [$vendorResolved[$key]->sourcePath, $guideline->sourcePath],
                    );
                }
            }
        }

        // Impose a deterministic order on the OUTPUT so emitted guidance is
        // byte-identical across platforms (the vendor-scan + injected-merge order is
        // otherwise filesystem-derived — APFS vs ext4 — driving CI auto-fix loops).
        // Output-only: the resolution loop above (which picks the --force winner +
        // records shadows) is untouched, so this changes ordering, never
        // precedence/collision semantics.
        //
        // Host-authored guidelines come FIRST and keep the loader's sortByName
        // order (sorting them by sourcePath would diverge from the loader's
        // filename order under nested dirs). Only the VENDOR/injected portion
        // (the actual non-determinism) is sorted, by (sourceVendor, sourcePath) —
        // both stable, not FS-derived; this also normalises injected guidelines,
        // which bypass the loader's sort.
        $vendorOut = array_values($vendorResolved);
        usort($vendorOut, static fn (Guideline $a, Guideline $b): int => [$a->sourceVendor ?? '', $a->sourcePath] <=> [$b->sourceVendor ?? '', $b->sourcePath]);

        return [...array_values($hostResolved), ...$vendorOut];
    }
}
