<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * 🛑 Everything an import will read from Read the Docs, read before the
 * import's transaction opens (§8.22.1, §8.22.4, RM-673).
 *
 * The API source paces its requests twelve seconds apart without a token, so
 * an import that read as it wrote held one transaction open for minutes, and
 * with it the organisation's audit chain, which each created project, version
 * and redirect locks until the commit. Every other audited change in that
 * organisation waited, and gave up when the lock wait ran out. This reads in
 * the order the importer will ask, keeps each answer, and keeps each failure
 * to throw at the same point the importer would have met it, so the import
 * behaves as before and writes in seconds.
 */
final class PrefetchedRtdSource implements RtdSource
{
    /** @var array<string, mixed> each answer or failure, by method and slug */
    private array $answers = [];

    private function __construct(private readonly string $description) {}

    /**
     * Read everything the import of this project will ask for.
     *
     * @throws PortabilityRefused when the project itself cannot be read, as the import would
     */
    public static function fetch(RtdSource $source, string $slug, ImportOptions $options): self
    {
        $fetched = new self($source->describe());
        $root = $source->project($slug);
        $fetched->answers['project:'.$slug] = $root;
        $fetched->projectTree($source, $root, $options);

        if ($options->includeSubprojects) {
            $subprojects = $fetched->keep('subprojects:'.$slug, static fn (): array => $source->subprojects($slug));

            foreach (is_array($subprojects) ? $subprojects : [] as $subproject) {
                if ($subproject instanceof RtdSubproject) {
                    $fetched->projectTree($source, $subproject->child, $options);
                }
            }
        }

        return $fetched;
    }

    public function project(string $slug): RtdProject
    {
        $answer = $this->answer('project:'.$slug);

        return $answer instanceof RtdProject ? $answer : throw new \LogicException('no project was read for '.$slug);
    }

    public function versions(string $slug): array
    {
        /** @var list<RtdVersion> */
        return $this->listAnswer('versions:'.$slug);
    }

    public function redirects(string $slug): ?array
    {
        $answer = $this->answer('redirects:'.$slug);

        /** @var list<RtdRedirect>|null */
        return is_array($answer) ? $answer : null;
    }

    public function subprojects(string $slug): array
    {
        /** @var list<RtdSubproject> */
        return $this->listAnswer('subprojects:'.$slug);
    }

    public function translations(string $slug): array
    {
        /** @var list<RtdProject> */
        return $this->listAnswer('translations:'.$slug);
    }

    public function describe(): string
    {
        return $this->description;
    }

    /** One project's versions, redirects and translations, with each translation's versions. */
    private function projectTree(RtdSource $source, RtdProject $project, ImportOptions $options): void
    {
        $slug = $project->slug;
        $this->keep('versions:'.$slug, static fn (): array => $source->versions($slug));

        if ($options->includeTranslations) {
            $translations = $this->keep('translations:'.$slug, static fn (): array => $source->translations($slug));

            foreach (is_array($translations) ? $translations : [] as $translation) {
                if ($translation instanceof RtdProject) {
                    $this->keep('versions:'.$translation->slug, static fn (): array => $source->versions($translation->slug));
                }
            }
        }

        $this->keep('redirects:'.$slug, static fn (): ?array => $source->redirects($slug));
    }

    /**
     * Read one answer now, keeping a failure to throw when it is asked for.
     *
     * @param  \Closure(): mixed  $read
     */
    private function keep(string $key, \Closure $read): mixed
    {
        try {
            return $this->answers[$key] = $read();
        } catch (\Throwable $failure) {
            $this->answers[$key] = $failure;

            return null;
        }
    }

    /** @throws \Throwable the failure the read met, where it met one */
    private function answer(string $key): mixed
    {
        if (! array_key_exists($key, $this->answers)) {
            throw new \LogicException('the import asked for '.$key.', which was not read before it began');
        }

        $answer = $this->answers[$key];

        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer;
    }

    /** @return list<mixed> */
    private function listAnswer(string $key): array
    {
        $answer = $this->answer($key);

        return is_array($answer) ? array_values($answer) : [];
    }
}
