<?php declare(strict_types=1);

namespace SanderMuller\BoostCore\Commands;

use SanderMuller\BoostCore\Config\BoostConfig;
use SanderMuller\BoostCore\Conventions\ConventionsBlockEmitter;
use SanderMuller\BoostCore\Conventions\ConventionsPass;
use SanderMuller\BoostCore\Conventions\ConventionsSchema;
use SanderMuller\BoostCore\Conventions\ConventionTokenLeakScanner;
use SanderMuller\BoostCore\Conventions\Diagnostic;
use SanderMuller\BoostCore\Conventions\EffectiveConventions;
use SanderMuller\BoostCore\Conventions\EmittedAgentFiles;
use SanderMuller\BoostCore\Conventions\LocalConventionsLoader;
use SanderMuller\BoostCore\Conventions\SchemaDiscovery;
use SanderMuller\BoostCore\Conventions\SlotTypeMismatchException;
use SanderMuller\BoostCore\Skills\SkillDependencyDiagnostics;
use SanderMuller\BoostCore\Sync\InstalledPackages;
use SanderMuller\BoostCore\Sync\SyncEngine;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * @internal
 */
final class ValidateCommand extends BoostBaseCommand
{
    public function __construct(
        // Injection seam for tests — null means "read the real Composer runtime
        // via InstalledPackages::fromComposer()". Mirrors WhereCommand/DoctorCommand.
        private readonly ?InstalledPackages $injectedPackages = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('boost:validate')
            ->setDescription("Validate boost.php's withConventions([...]) against allowlisted vendors' schemas.")
            ->addWorkingDirOption()
            ->addConfigOption()
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Exit non-zero (1) on any error-level diagnostic.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit machine-readable diagnostics for CI tooling.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $projectRoot = $this->resolveProjectRoot($input);

        $configFile = $this->configFileOption($input);
        $config = $this->loadConfig($io, $projectRoot, $configFile);
        if (! $config instanceof BoostConfig) {
            return self::FAILURE;
        }

        $packages = $this->injectedPackages ?? InstalledPackages::fromComposer();
        $allowedVendors = $config->allowedVendors;
        $discovery = new SchemaDiscovery($packages);
        ['sources' => $sources, 'diagnostics' => $discoveryDiagnostics] = $discovery->discover($allowedVendors);

        $json = (bool) $input->getOption('json');
        $strict = (bool) $input->getOption('strict');
        $verboseInfo = $output->isVerbose();

        // Conventions-token observability: on-disk leak scan over the
        // EMITTED set (guidance, SKILL.md + subagents, incl. gitignored copies).
        // Runs regardless of declared schemas — a surviving `boost:conv` fence
        // opener is a leak with or without a live schema, and prose tokens still
        // classify (unknown-slot when no schema is composed). Each leak is an
        // error-level diagnostic, so `boost validate --strict` (the CI recipe)
        // hard-fails on a leaked token.
        $leakDiagnostics = $this->leakDiagnostics($projectRoot, $config, $packages, $configFile);

        // Skill-dependency checks (`metadata.boost-requires`) over the same
        // resolved universe a sync would ship: malformed = ERROR (authoring-side
        // CI gate — sync itself only warns), unsatisfied = WARNING,
        // cross-tag-boundary = INFO.
        $dependencyDiagnostics = $this->skillDependencyDiagnostics($projectRoot, $packages, $configFile);

        if ($sources === []) {
            if ($leakDiagnostics === [] && $dependencyDiagnostics === []) {
                if ($json) {
                    $output->writeln(json_encode([
                        'diagnostics' => array_map(static fn (Diagnostic $d): array => $d->toArray(), $discoveryDiagnostics),
                        'summary' => ['clean' => $discoveryDiagnostics === [], 'count' => count($discoveryDiagnostics)],
                    ], JSON_THROW_ON_ERROR));
                } else {
                    $io->info('no conventions schemas declared by any allowlisted vendor — nothing to validate');
                    foreach ($discoveryDiagnostics as $diagnostic) {
                        $output->writeln($this->formatLine($diagnostic));
                    }
                }

                return self::SUCCESS;
            }

            // No schema to validate against, but emitted output carries leaked
            // tokens or dependency findings — surface them through the normal
            // render + exit path.
            return $this->render($io, $output, [...$discoveryDiagnostics, ...$leakDiagnostics, ...$dependencyDiagnostics], $json, $strict, $verboseInfo);
        }

        // Schema-version handshake enforcement (spec §3.9), identical to the sync
        // path (ConventionsPass::build): an out-of-range vendor is dropped + gets an
        // ERROR diagnostic, so `validate --strict` fails on a host/vendor
        // schema-version mismatch. Seed = the host's effective version.
        $seed = (new ConventionsBlockEmitter())->scaffoldSeed($sources);
        ['applied' => $applied, 'diagnostics' => $versionDiagnostics] = ConventionsSchema::enforceSchemaVersion($sources, $seed);

        /** @var list<Diagnostic> $diagnostics */
        $diagnostics = [...$discoveryDiagnostics, ...$versionDiagnostics];

        // Source of truth is BoostConfig::$conventions, not CLAUDE.md. Validate
        // over the IN-RANGE subset only (matches what sync would apply).
        if ($applied !== []) {
            $schema = new ConventionsSchema($applied);
            $diagnostics = [
                ...$diagnostics,
                ...$schema->validate($config->conventions),
                ...$this->localConventionsDiagnostics($projectRoot, $configFile, $config, $schema),
            ];
        }

        $diagnostics = [
            ...$diagnostics,
            ...$leakDiagnostics,
            ...$dependencyDiagnostics,
            ...$this->legacyRefDiagnostics($projectRoot, $config, $packages),
        ];

        return $this->render($io, $output, $diagnostics, $json, $strict, $verboseInfo);
    }

    /**
     * The per-developer conventions layer, checked the way sync applies it.
     *
     * @return list<Diagnostic>
     */
    private function localConventionsDiagnostics(string $projectRoot, ?string $configFile, BoostConfig $config, ConventionsSchema $schema): array
    {
        try {
            $composed = $schema->compose();
        } catch (SlotTypeMismatchException) {
            return []; // already reported by validate()
        }

        $diagnostics = array_map(
            static fn (string $slot): Diagnostic => Diagnostic::warning($slot, 'slot is marked `"local": true` but has no schema `default` — without a per-developer value (on CI, in a fresh checkout) its tokens need a fallback, or they fail to render'),
            EffectiveConventions::localSlotsWithoutDefault($composed),
        );

        $local = (new LocalConventionsLoader())->forProject($projectRoot, $configFile, $config);
        foreach ($local->loadedFiles() as $file) {
            $diagnostics[] = Diagnostic::info(null, sprintf('per-developer conventions loaded from %s', $file));
        }

        return [
            ...$diagnostics,
            ...$local->diagnostics,
            ...EffectiveConventions::resolve($config->conventions, $local, $schema, $composed)->diagnostics,
        ];
    }

    /**
     * Skill-dependency diagnostics over the inspection-resolved skill set —
     * the exact set (incl. rescues) a sync would ship. Inspection failures
     * (e.g. a skill-name collision) degrade to a single warning rather than
     * aborting the conventions validation this command primarily owns.
     *
     * @return list<Diagnostic>
     */
    private function skillDependencyDiagnostics(string $projectRoot, InstalledPackages $packages, ?string $configFile): array
    {
        try {
            $inspection = SyncEngine::default($packages, $configFile)->resolveForInspection($projectRoot);
        } catch (Throwable $throwable) {
            return [Diagnostic::warning(null, 'skill-dependency check skipped — skill resolution failed: ' . $throwable->getMessage())];
        }

        return SkillDependencyDiagnostics::diagnostics(
            $inspection['skills'],
            $inspection['skillDependencyWarnings'],
            $inspection['skillMalformedRequires'],
        );
    }

    /**
     * On-disk conventions-token leak scan → error-level diagnostics.
     * One diagnostic per leaked token, slotted by the leaked path, with the
     * classified cause (resolves-but-unrendered → re-sync; resolver error → its
     * message; surviving fence opener → unprocessed-fence remedy).
     *
     * A hit can also be an escaped token, which is a literal. Only a render tells
     * the two apart, so a hit costs one check-only sync and a clean scan costs none.
     *
     * @return list<Diagnostic>
     */
    private function leakDiagnostics(string $projectRoot, BoostConfig $config, InstalledPackages $packages, ?string $configFile): array
    {
        $scanner = ConventionTokenLeakScanner::fromConfig($packages, $config);
        $leaks = $scanner->errorDiagnostics($projectRoot, $config);
        if ($leaks === []) {
            return [];
        }

        try {
            $result = SyncEngine::default($packages, $configFile)->sync($projectRoot, checkOnly: true);
        } catch (Throwable) {
            return $leaks;
        }

        return $scanner->errorDiagnostics($projectRoot, $config, $result->renderedPaths());
    }

    /**
     * Proactive legacy `$.<slot-root>` reference scan over the EMITTED set. Such
     * refs are NEVER resolved by boost-core (it only detects them; they emit
     * literally), and because the `## Project Conventions` block renders into AGENTS.md only
     * they dangle unresolved for agents with another guidance file — a correctness gap, not just
     * cosmetics. Advisory (warning-level): does NOT fail `--strict`, since a
     * legacy ref may be mid-migration. De-duplicated by ref, slotted by the first
     * emitted file it appears in.
     *
     * @return list<Diagnostic>
     */
    private function legacyRefDiagnostics(string $projectRoot, BoostConfig $config, InstalledPackages $packages): array
    {
        $inliner = ConventionsPass::build($packages, $config)->inliner();

        $seen = [];
        foreach (EmittedAgentFiles::default()->forConfig($projectRoot, $config) as $file) {
            $content = (string) @file_get_contents($file['absolute']);
            foreach ($inliner->legacyRefsIn($content) as $ref) {
                $seen[$ref] ??= $file['relative'];
            }
        }

        $diagnostics = [];
        foreach ($seen as $ref => $relative) {
            $diagnostics[] = Diagnostic::warning(
                $relative,
                sprintf(
                    'legacy conventions reference `%s` is emitted literally — boost-core never resolves `$.` refs, and the Project Conventions block renders into `AGENTS.md` only, so it does not resolve for agents that read a different guidance file. Migrate it to a `<!--boost:conv path="…" mode="…"-->` token, or inline the value.',
                    $ref,
                ),
            );
        }

        return $diagnostics;
    }

    /**
     * @param  list<Diagnostic>  $diagnostics
     */
    private function render(SymfonyStyle $io, OutputInterface $output, array $diagnostics, bool $json, bool $strict, bool $verboseInfo): int
    {
        $hasError = false;
        foreach ($diagnostics as $diagnostic) {
            if ($diagnostic->isError()) {
                $hasError = true;
                break;
            }
        }

        if ($json) {
            $output->writeln(json_encode([
                'diagnostics' => array_map(static fn (Diagnostic $d): array => $d->toArray(), $diagnostics),
                'summary' => ['clean' => $diagnostics === [], 'count' => count($diagnostics)],
            ], JSON_THROW_ON_ERROR));
        } elseif ($diagnostics === []) {
            $io->success('Project Conventions valid against all allowlisted vendor schemas.');
        } else {
            foreach ($diagnostics as $diagnostic) {
                if ($diagnostic->level === Diagnostic::LEVEL_INFO && ! $verboseInfo) {
                    continue;
                }

                $output->writeln($this->formatLine($diagnostic));
            }
        }

        return $strict && $hasError ? self::FAILURE : self::SUCCESS;
    }

    private function formatLine(Diagnostic $diagnostic): string
    {
        $glyph = match ($diagnostic->level) {
            Diagnostic::LEVEL_ERROR => '<fg=red>✗</>',
            Diagnostic::LEVEL_WARNING => '<fg=yellow>⚠</>',
            Diagnostic::LEVEL_INFO => '<fg=cyan>ℹ</>',
            default => ' ',
        };

        $slot = $diagnostic->slot === null ? '' : "{$diagnostic->slot}: ";
        $vendor = $diagnostic->vendor === null ? '' : " (declared by {$diagnostic->vendor})";

        return "{$glyph} {$slot}{$diagnostic->message}{$vendor}";
    }
}
