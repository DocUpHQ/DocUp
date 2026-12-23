<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds\Toolchain;

use App\Builds\BuildEnvironment;
use App\Builds\BuildPipeline;
use App\Composition\SinglePass\GeneratedComposition;
use App\Config\BuildJobs;
use App\Config\ConfigRefused;
use App\Config\ConfigRejection;
use App\Config\DocupConfig;
use App\Config\HtmlContext;
use App\Config\ShellSemantics;

/**
 * One preset, one configuration file and one checkout, resolved into the two
 * scripts a build runs.
 *
 * This is where §8.4's halves meet: the preset supplies the predefined
 * pipeline (§11.4), the configuration supplies the hooks and replacements
 * (§8.4.3) or discards the pipeline entirely (§8.4.4), and §8.4.10 decides
 * what shell they run under. Keeping the join here means
 * {@see ToolchainPreset} stays data and {@see BuildPipeline} stays
 * a sequence of stages.
 *
 * 🛑 **Repository values reach the script as environment variables, never as
 * text spliced into a command.** A quoted `"$DOCUP_CONFIGURATION"` is one
 * word whatever is in it. The exceptions are §8.4.2's `python.install`
 * entries, where the count is unbounded so a variable per entry is not
 * available — those are single-quote escaped by {@see quote()}, which is the
 * same guarantee reached a different way.
 */
final readonly class ToolchainPlan
{
    /** Scratch inside the workspace: doctrees, caches, anything not published. */
    public const WORK_PATH = '/workspace/work';

    private function __construct(
        public ToolchainPreset $preset,
        public DocupConfig $config,
        public BuildJobs $jobs,
        public ShellSemantics $semantics,
        public string $sourceDir,
        public ?string $configuration,
        public HtmlContext $htmlContext,

        /*
         * 🛑 §8.7.12's generated playbook, present only in `single_pass`.
         *
         * Null is `mount` mode, which is every project by default and is
         * the shape this class had for six phases: one source, the
         * repository's own generator configuration. When it is present it
         * REPLACES the configuration path rather than adding to it — see
         * {@see self::environment()} — because the whole point of the mode
         * is that the repository's file is not the one read.
         */
        public ?GeneratedComposition $composition = null,
    ) {}

    /**
     * The virtual environment a Python toolchain installs into (RM-389).
     *
     * It sees the image's packages, so a repository that lists `sphinx` beside
     * its extensions downloads only the extensions, and one that asks for
     * another version of it gets that version.
     */
    private const string CREATE_VIRTUALENV = 'python -m venv --system-site-packages "$DOCUP_VIRTUALENV_PATH"';

    /**
     * The same plan, composed from several sources (§8.7.12).
     *
     * A separate method rather than a constructor argument because the
     * composition cannot exist until the plan does: the generator is
     * chosen by the preset, and the preset is what `resolve()` works out.
     */
    public function composedWith(GeneratedComposition $composition): self
    {
        return new self(
            preset: $this->preset,
            config: $this->config,
            jobs: $this->jobs,
            semantics: $this->semantics,

            /*
             * The PARENT of the checkouts. Every slot is a child of it, the
             * generated playbook names each one absolutely, and the script's
             * own `cd` has somewhere to land that belongs to no single
             * contributing repository.
             */
            sourceDir: BuildEnvironment::REPOSITORY_PATH,
            configuration: $this->configuration,

            // §8.4.7 (RM-244): the checkouts belong to several repositories,
            // so no single repository's links are right for all of them.
            htmlContext: HtmlContext::none(),
            composition: $composition,
        );
    }

    /**
     * Resolve a plan, or refuse with a §8.4 identifier.
     *
     * @param  string  $sourcePath  the component's `source_path`, relative
     * @param  list<string>  $presentFiles  what the fetcher saw, relative to `source_path`
     * @param  HtmlContext  $htmlContext  at the repository root; placed here, in the configuration's directory
     *
     * @throws ConfigRefused
     */
    public static function resolve(
        DocupConfig $config,
        string $sourcePath,
        array $presentFiles,
        HtmlContext $htmlContext,
        ShellSemantics $semantics = ShellSemantics::Strict,
    ): self {
        $declared = $config->declaredToolchain();

        /*
         * §8.4.4: `build.commands` "MUST discard the predefined pipeline
         * entirely", so a file carrying it needs no preset at all — which is
         * how a generator nobody has written a preset for still works today.
         * It is checked before the toolchain so that `build.commands` plus a
         * `toolchain:` is the commands, not a confusing half of each.
         */
        if ($declared === null && ! $config->hasCommands()) {
            /*
             * 🛑 Inferred only when the answer is unambiguous: exactly one
             * preset's marker files are in the checkout.
             *
             * Not a convenience. A repository holding `mkdocs.yml` and
             * nothing else has said which generator it uses as plainly as a
             * `toolchain:` key would, and refusing it would lose a case
             * that works, for no gain in safety — the generator
             * is decided by a file in the repository either way. What is
             * refused is the case where guessing would be guessing: zero
             * matches, or several. A repository with both `mkdocs.yml` and
             * `docusaurus.config.js` gets a refusal naming both, because
             * picking one would produce a different site from the one its
             * author expected with no line anywhere saying why. The
             * inference is narrated by the pipeline either way.
             */
            $matches = ToolchainPresets::suggestionsFor($presentFiles);

            if (count($matches) !== 1) {
                throw ConfigRefused::of(
                    ConfigRejection::NoToolchain,
                    $matches === []
                        ? 'no generator could be inferred from the checkout'
                        : 'the checkout matches several generators: '.implode(', ', $matches),
                );
            }

            $declared = $matches[0];
        }

        $preset = ToolchainPresets::get($declared ?? 'mkdocs');

        $configuration = $config->hasCommands()
            ? null
            : $preset->resolveConfiguration($config, $presentFiles);

        if ($configuration === null && $preset->configurationRequired && ! $config->hasCommands()) {
            throw ConfigRefused::of(
                ConfigRejection::MissingGeneratorConfiguration,
                $preset->name.' needs one of: '.implode(', ', $preset->configurationCandidates),
            );
        }

        $relative = trim($sourcePath, '/');

        return new self(
            preset: $preset,
            config: $config,
            jobs: $config->jobs(),
            semantics: $semantics,
            sourceDir: BuildEnvironment::REPOSITORY_PATH.($relative === '' ? '' : '/'.$relative),
            configuration: $configuration,

            /*
             * 🛑 §8.4.7 (RM-244): the configuration's directory, from the
             * repository root. Placed here because this is the first point
             * at which both halves are known: `source_path`, and the file
             * the preset found above, which `.docup.yaml` usually leaves to
             * inference. `build.commands` has no configuration, so its
             * links start from the component's directory.
             */
            htmlContext: $htmlContext->inDirectory(
                $relative.'/'.($configuration === null ? '' : dirname($configuration)),
            ),
        );
    }

    /**
     * The variables both stages receive, on top of §8.4.6's scoped set.
     *
     * 🛑 Every name is `DOCUP_*` or comes from the preset's own file. Nothing
     * here is project-scoped (§8.4.6, §8.7.10): a configuration path, a
     * builder name and a strict flag are facts about the component's source.
     *
     * @return array<string, string>
     */
    public function environment(): array
    {
        /*
         * 🛑 In `single_pass` the generator is pointed at DocUp's file
         * and at nothing else, which is what makes §8.7.12's guarantee
         * hold: a contributing repository's own `antora-playbook.yml` is
         * still on disk and is simply never named.
         *
         * The configuration is joined as it stands. A declared one is a
         * schema `repositoryPath`, which refuses a leading slash before a
         * plan exists, and the presets' candidates have none.
         */
        $configuration = $this->composition instanceof GeneratedComposition
            ? $this->composition->path()
            : ($this->configuration === null ? '' : $this->sourceDir.'/'.$this->configuration);

        return array_merge(
            $this->preset->environment,
            $this->htmlContext->forEnvironment(),
            [
                'DOCUP_SOURCE_DIR' => $this->sourceDir,
                'DOCUP_WORK_DIR' => self::WORK_PATH,
                'DOCUP_TOOLCHAIN' => $this->preset->key,
                'DOCUP_CONFIGURATION' => $configuration,
                'DOCUP_CONFIGURATION_DIR' => $configuration === '' ? $this->sourceDir : dirname($configuration),
                'DOCUP_BUILDER' => $this->config->sphinxBuilder(),

                /*
                 * Unquoted at the point of use, so that an empty value adds
                 * no argument at all. Safe only because the value is the
                 * preset's own literal, never a repository's.
                 */
                'DOCUP_STRICT' => $this->config->failOnWarning($this->preset->configurationKey)
                    ? $this->preset->strictFlag
                    : '',
            ],
        );
    }

    /**
     * §8.5.6's `environment` stage, or null when it has no work.
     *
     * 🛑 Null rather than an empty script, because the difference is a
     * container start on every build. A preset with no dependencies to install and
     * a repository with no hooks is the `skipped.toolchain_prebaked` case, and saying
     * so beats a container that runs `true`.
     */
    public function environmentScript(): ?string
    {
        $lines = [];

        /*
         * 🛑 §8.7.12's composition, written FIRST — before
         * `post_checkout`, which §8.5.7 puts in this stage and which is the
         * repository's own code. A hook that ran before the playbook
         * existed could watch for the file and race it; writing first
         * means the only state a hook can observe is the finished one.
         */
        if ($this->composition instanceof GeneratedComposition) {
            $lines = array_merge($lines, $this->section('composition', $this->composition->commands()));
        }

        /*
         * 🛑 §8.5.7: "All user-defined hooks **including `post_checkout`**
         * MUST run in the build sandbox, never the fetcher." This is the
         * first sandboxed stage, so this is where it goes. Read the Docs
         * runs it in the credentialed context, and §8.5.7 says plainly that
         * doing so "voids the entire credential separation".
         */
        $lines = array_merge($lines, $this->section('post_checkout', $this->jobs->hook('post_checkout')));
        $lines = array_merge($lines, $this->section(
            'system_dependencies',
            $this->jobs->stepsFor('system_dependencies', []),
        ));

        $install = $this->jobs->stepsFor('install', array_merge(
            $this->preset->steps['install'] ?? [],
            $this->pythonInstallCommands(),
        ));
        $create = $this->preset->stepCommands('create_environment', $this->jobs);

        // Only when there is something to put in it: an empty environment
        // would cost every Python build a container it does not need.
        if ($this->preset->virtualenv && ($install !== [] || $create !== [])) {
            $create = $this->jobs->stepsFor('create_environment', [
                ...($this->preset->steps['create_environment'] ?? []),
                self::CREATE_VIRTUALENV,
            ]);
        }

        $lines = array_merge($lines, $this->section('create_environment', $create));

        if ($create !== []) {
            $lines = array_merge($lines, $this->useVirtualenv());
        }

        $lines = array_merge($lines, $this->section('install', $install));

        return $lines === [] ? null : $this->wrap($lines);
    }

    /** §8.5.6's `build` stage. Always present: it is what produces the site. */
    public function buildScript(): string
    {
        if ($this->config->hasCommands()) {
            /*
             * §8.4.4: the author owns every step. No preset commands, no
             * per-format wrapper, and `$DOCUP_OUTPUT/html` is theirs to
             * create — `collect` will tell them if they did not (§8.4.5).
             */
            return $this->wrap([...$this->useVirtualenv(), ...$this->section('commands', $this->config->commands())]);
        }

        $lines = [...$this->useVirtualenv(), ...$this->section('pre_build', $this->jobs->hook('pre_build'))];

        foreach ($this->formats() as $format) {
            $lines = array_merge($lines, $this->section(
                'build:'.$format,
                $this->preset->formatCommands($format, $this->jobs),
            ));
        }

        return $this->wrap(array_merge($lines, $this->section('post_build', $this->jobs->hook('post_build'))));
    }

    /**
     * The §8.4.5 formats this build emits.
     *
     * `html` always, because `html/index.html` is mandatory. The offline
     * formats are §8.4.2's `formats` key intersected with what the preset can
     * actually produce, so a repository asking for `formats: all` gets what its
     * preset can build rather than a refusal.
     *
     * @return list<string>
     */
    public function formats(): array
    {
        $formats = ['html'];

        foreach ($this->config->formats() as $format) {
            if ($format !== 'html' && $this->preset->supportsFormat($format)) {
                $formats[] = $format;
            }
        }

        return $formats;
    }

    /**
     * Use the virtual environment, in a stage that finds one (RM-389).
     *
     * 🛑 The install stage and the build stage are two containers, and all
     * they share is the workspace. The build user cannot write to the image's
     * own packages, so without this pip installs into `$HOME`, which is a
     * tmpfs that ends with the first container: the install succeeds, and the
     * build cannot import what it installed.
     *
     * Tested for rather than assumed, because the author may have replaced
     * `create_environment`, as Read the Docs' own guide for uv does.
     *
     * `PYTHONPATH` as well as `PATH`, because the image's `sphinx-build` and
     * `mkdocs` name the image's interpreter in their first line. It would run
     * them without looking in the environment at all.
     *
     * @return list<string>
     */
    private function useVirtualenv(): array
    {
        if (! $this->preset->virtualenv) {
            return [];
        }

        return [
            'if [ -x "$DOCUP_VIRTUALENV_PATH/bin/python" ]; then',
            '  export VIRTUAL_ENV="$DOCUP_VIRTUALENV_PATH" PATH="$DOCUP_VIRTUALENV_PATH/bin:$PATH"',
            '  PYTHONPATH="$(python -c \'import sysconfig; print(sysconfig.get_path("purelib"))\')"',
            '  export PYTHONPATH',
            'fi',
        ];
    }

    /**
     * §8.4.2's `python.install`, as pip invocations.
     *
     * @return list<string>
     */
    private function pythonInstallCommands(): array
    {
        $commands = [];

        foreach ($this->config->pythonInstall() as $entry) {
            $requirements = $entry['requirements'] ?? null;

            if (is_string($requirements)) {
                $commands[] = 'python -m pip install --no-input -r '.self::quote($requirements);

                continue;
            }

            $path = $entry['path'] ?? null;

            if (! is_string($path)) {
                continue;
            }

            $extras = [];

            foreach (is_array($entry['extra_requirements'] ?? null) ? $entry['extra_requirements'] : [] as $extra) {
                if (is_string($extra)) {
                    $extras[] = $extra;
                }
            }

            /*
             * 🛑 Always a path to pip (RM-577, §8.4.2). pip reads an argument
             * as a path only when it starts with a dot or holds a slash, so
             * `path: mylib` asked PyPI for a package called mylib, and whoever
             * registered that name ran code with the component's secrets.
             */
            if (! str_starts_with($path, '.') && ! str_starts_with($path, '/')) {
                $path = './'.$path;
            }

            $target = $extras === [] ? $path : $path.'['.implode(',', $extras).']';

            /*
             * 🛑 Every method is pip (RM-791, B14-15). Neither uv nor
             * setuptools is in the build images, so `method: uv` failed with
             * "uv: command not found" and `method: setuptools` with "No module
             * named setuptools". pip builds a `setup.py` project through its
             * own build backend, in isolation, and installs what `uv pip
             * install` would; both values are kept so a Read the Docs file
             * still reads.
             */
            $commands[] = 'python -m pip install --no-input '.self::quote($target);
        }

        return $commands;
    }

    /**
     * One named group of commands, each echoed before it runs.
     *
     * 🛑 **Echoed, not `set -x`.** `set -x` prints each command *after*
     * expansion, which would put the value of every variable the line touches
     * into the build log — including §8.5.25's component secrets, which are
     * in the environment precisely so they are not in the file. Echoing the
     * literal text shows the author what ran without showing anybody what it
     * ran with. §8.5.21 redacts the log as well; neither measure is a reason
     * to drop the other.
     *
     * @param  list<string>  $commands
     * @return list<string>
     */
    private function section(string $name, array $commands): array
    {
        if ($commands === []) {
            return [];
        }

        $lines = ['', 'printf \'\\n--- '.$name.' ---\\n\''];

        foreach ($commands as $command) {
            $lines[] = 'printf \'$ %s\\n\' '.self::quote($command);
            $lines[] = $command;
        }

        return $lines;
    }

    /**
     * §8.4.10's prologue, and the scratch directory the presets assume.
     *
     * @param  list<string>  $lines
     */
    private function wrap(array $lines): string
    {
        $header = [
            '#!'.$this->semantics->shell(),
            '# Generated by DocUp (§8.4.10). Do not edit: the runner writes this',
            '# file outside the workspace and mounts it read-only into the build.',
            $this->semantics->prologue(),
            'mkdir -p "$DOCUP_WORK_DIR" "$DOCUP_OUTPUT"',
            'cd "$DOCUP_SOURCE_DIR"',
        ];

        return implode("\n", array_merge($header, $lines))."\n";
    }

    /**
     * POSIX single-quote escaping.
     *
     * The one correct way: a single-quoted string ends at the next `'`, and
     * `'\''` closes, escapes and reopens. Nothing inside is interpreted —
     * no `$`, no backtick, no backslash — which is the property that makes
     * this safe where double quotes are not.
     */
    public static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
