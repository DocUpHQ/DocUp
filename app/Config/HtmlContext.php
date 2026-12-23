<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Config;

use App\Source\Provider;

/**
 * §8.4.7's `html_context`, so that "Edit this page" works.
 *
 * > "The system MUST inject `html_context` equivalents so 'Edit this page'
 * > links work, **per component mount** — which in a composed project is
 * > harder than Read the Docs' version and more valuable."
 *
 * Harder, because on Read the Docs a page belongs to one repository and here
 * `/guide/intro.html` and `/api/client.html` can come from two different ones
 * mounted side by side. More valuable for the same reason: the link is right
 * on every page of a composed site, which is where a single repository-wide
 * edit URL is wrong on most of them.
 *
 * 🛑 **Every value here is component- or ref-scoped (§8.4.6).** The provider,
 * the repository, the ref and the path to the generator's configuration are
 * all facts about the source; none of them is a fact about a consuming
 * project, so injecting them costs no cross-project reuse and they are
 * already in the content key through `commit_sha` and the config digest.
 * `current_version`, `versions` and `slug` — which Read the Docs also puts in
 * `html_context` — are project-scoped and are **not** here. Those are emitted
 * at serve time (§8.11.9) by the side that knows which project is asking.
 *
 * 🛑 **Userinfo is stripped from the clone URL before anything is derived
 * from it.** A clone URL may legitimately carry `https://x-token:…@host/…`
 * from an operator's configuration, and an edit link is rendered into every
 * page of the published site.
 */
final readonly class HtmlContext
{
    private function __construct(
        public string $provider,
        public string $owner,
        public string $repository,
        public string $ref,
        public string $configurationPath,
        public string $host,
        /** Which URL form the forge's pages take: its provider's, or the host's guess when none was given. */
        private string $form = '',
    ) {}

    /**
     * The context at the repository root. {@see self::inDirectory()} places it.
     *
     * @param  string  $cloneUrl  as stored on the repository row
     * @param  string  $ref  the branch or tag this build is of
     * @param  Provider|null  $forge  🛑 the repository's provider, which decides the link's form (RM-602); null guesses from the host
     */
    public static function fromCloneUrl(string $cloneUrl, string $ref, ?Provider $forge = null): self
    {
        $host = '';
        $path = '';

        // `scp`-style SSH remotes (`git@github.com:owner/repo.git`) are not
        // URLs and `parse_url` reads them as a path with no host, so they are
        // normalised first rather than special-cased afterwards.
        if (preg_match('#^(?:[^@/]+@)?([A-Za-z0-9.-]+):(?!//)(.+)$#', $cloneUrl, $matches) === 1) {
            $host = $matches[1];
            $path = $matches[2];
        } else {
            $parts = parse_url($cloneUrl);

            if (is_array($parts)) {
                $host = is_string($parts['host'] ?? null) ? $parts['host'] : '';
                $path = is_string($parts['path'] ?? null) ? $parts['path'] : '';

                // 🛑 A forge on its own port keeps it (RM-602): the link went to the default port.
                if (is_int($parts['port'] ?? null) && $host !== '' && ! in_array($parts['scheme'] ?? '', ['ssh', 'git'], true)) {
                    $host .= ':'.$parts['port'];
                }
            }
        }

        $path = trim($path, '/');
        $path = preg_replace('/\.git$/', '', $path) ?? $path;

        $segments = $path === '' ? [] : explode('/', $path);
        $repository = $segments === [] ? '' : (string) array_pop($segments);
        $owner = implode('/', $segments);

        return new self(
            provider: self::providerFor($host, $forge),
            owner: $owner,
            repository: $repository,
            ref: $ref,
            configurationPath: '/',
            host: $host,
            form: self::formFor($host, $forge),
        );
    }

    /**
     * A context that names no repository: every variable is empty, so no
     * preset injects a link.
     *
     * For §8.7.12's single pass, where one build reads checkouts from
     * several repositories under one root. The primary repository's
     * template would link every other repository's pages to a file in the
     * wrong place. No link is the honest answer until each source's own
     * repository reaches the generated playbook.
     */
    public static function none(): self
    {
        return new self(provider: '', owner: '', repository: '', ref: '', configurationPath: '/', host: '');
    }

    /**
     * The same context, for a generator configuration in `$directory`.
     *
     * 🛑 §8.4.7 (RM-244): only `ToolchainPlan::resolve()` can call this
     * with the right path, because only it knows both halves: the
     * component's `source_path`, and the configuration file the preset
     * found, which is inferred from the checkout when `.docup.yaml` names
     * none. The pipeline used to build the path from the declared
     * configuration alone. A component below the repository root, or a
     * repository that let the preset find `docs/conf.py`, then linked every
     * page to a file that does not exist.
     *
     * @param  string  $directory  relative to the repository root; `''` or `.` is the root
     */
    public function inDirectory(string $directory): self
    {
        return new self(
            provider: $this->provider,
            owner: $this->owner,
            repository: $this->repository,
            ref: $this->ref,
            configurationPath: self::normalisePath($directory),
            host: $this->host,
            form: $this->form,
        );
    }

    /**
     * The context as build variables, which each preset spells in its
     * generator's own vocabulary.
     *
     * 🛑 Variables rather than arguments DocUp writes into the script: a
     * preset quotes each one where it uses it (`"$DOCUP_VCS_REF"`), so a ref
     * or an owner holding a space, a quote or a `$` reaches the generator as
     * one literal value and is never re-read as shell. Generators whose
     * configuration is code (Docusaurus, Starlight, VitePress) read the two
     * templates directly; the author guide's "Edit this page" section says
     * how.
     *
     * @return array<string, string>
     */
    public function forEnvironment(): array
    {
        return [
            'DOCUP_VCS_PROVIDER' => $this->provider,
            'DOCUP_VCS_HOST' => $this->host,
            'DOCUP_VCS_OWNER' => $this->owner,
            'DOCUP_VCS_REPOSITORY' => $this->repository,
            'DOCUP_VCS_REF' => $this->ref,
            'DOCUP_VCS_URL' => $this->repositoryUrl(),
            'DOCUP_CONF_PATH' => $this->configurationPath,
            'DOCUP_EDIT_URL_TEMPLATE' => $this->editUrlTemplate(),
            'DOCUP_CONF_EDIT_URL_TEMPLATE' => $this->configurationEditUrlTemplate(),
        ];
    }

    /**
     * The repository's web address, or `''` when the clone URL does not
     * name a host, an owner and a repository.
     */
    public function repositoryUrl(): string
    {
        if ($this->host === '' || $this->owner === '' || $this->repository === '') {
            return '';
        }

        // Bitbucket Data Center clones from /scm/<project>/<repo> and shows it at /projects/<project>/repos/<repo>.
        if ($this->form === 'bitbucket_server' && str_starts_with($this->owner, 'scm/')) {
            return 'https://'.$this->host.'/projects/'.substr($this->owner, 4).'/repos/'.$this->repository;
        }

        return 'https://'.$this->host.'/'.$this->owner.'/'.$this->repository;
    }

    /**
     * Where a page's source is edited, with `{path}` from the repository root.
     *
     * Left as a template rather than resolved per page because the per-page
     * half belongs to whatever knows the page: the generator at build time,
     * or §8.15's addons at read time for a composed site, where the same URL
     * grammar has to serve pages from several repositories.
     */
    public function editUrlTemplate(): string
    {
        return $this->template('');
    }

    /**
     * The same template, with `{path}` from the generator configuration's
     * directory.
     *
     * Most generators name a page from there: mdBook's `{path}` is
     * `src/intro.md` beside `book.toml`, and Docusaurus joins its site
     * directory to each document's path. A component two directories below
     * the repository root would otherwise have to rebuild this from
     * `DOCUP_CONF_PATH` in its own configuration.
     */
    public function configurationEditUrlTemplate(): string
    {
        return $this->template(ltrim($this->configurationPath, '/'));
    }

    /** @param  string  $directory  `''`, or a path ending in `/` */
    private function template(string $directory): string
    {
        $base = $this->repositoryUrl();

        if ($base === '' || $this->form === '') {
            return '';
        }

        /*
         * 🛑 Each segment of the ref escaped (RM-602): a branch named `fix#12`
         * made the browser drop everything after the `#`. And each forge's
         * own form: Gitea and Forgejo edit at `/_edit/`, Bitbucket Data
         * Center has no edit page and browses with `?at=`, and a generic
         * server, whose form nobody knows, gets no link rather than a broken one.
         */
        // Only what a path segment cannot hold is escaped (RFC 3986 pchar), so `$` and `+` stay as they are.
        $ref = (string) preg_replace_callback(
            "~[^A-Za-z0-9\\-._\\~!$&'()*+,;=:@/]~",
            static fn (array $match): string => rawurlencode($match[0]),
            $this->ref,
        );

        return match ($this->form) {
            'bitbucket' => $base.'/src/'.$ref.'/'.$directory.'{path}?mode=edit',
            'bitbucket_server' => $base.'/browse/'.$directory.'{path}?at='.rawurlencode($this->ref),
            'gitea' => $base.'/_edit/'.$ref.'/'.$directory.'{path}',
            'gitlab' => $base.'/-/edit/'.$ref.'/'.$directory.'{path}',
            default => $base.'/edit/'.$ref.'/'.$directory.'{path}',
        };
    }

    /**
     * The URL form of the forge's pages (RM-602): from the repository's
     * provider where it is known, guessed from the host where it is not, and
     * none for a generic server.
     */
    private static function formFor(string $host, ?Provider $forge): string
    {
        return match ($forge) {
            Provider::GitHub => 'github',
            Provider::GitLab => 'gitlab',
            Provider::Gitea, Provider::Forgejo => 'gitea',
            Provider::BitbucketCloud => 'bitbucket',
            Provider::BitbucketServer => 'bitbucket_server',
            Provider::Generic => '',
            null => self::providerFor($host),
        };
    }

    /**
     * Which vocabulary the theme expects.
     *
     * Self-hosted Forgejo, Gitea and GitLab are all reached by host name, so
     * an unknown host falls back to `github` — not because it is GitHub, but
     * because `display_github` is the flag every Sphinx theme actually
     * implements, and the URL shape `/edit/<ref>/<path>` is the one Forgejo,
     * Gitea and GitLab share with it. A theme that honoured a `display_gitea`
     * nobody emits would render no link at all, which is strictly worse than
     * a correct link under a historical name.
     */
    private static function providerFor(string $host, ?Provider $forge = null): string
    {
        if ($forge === Provider::BitbucketCloud || $forge === Provider::BitbucketServer) {
            return 'bitbucket';
        }

        if ($forge === Provider::GitLab) {
            return 'gitlab';
        }

        $host = strtolower($host);

        if (str_contains($host, 'bitbucket')) {
            return 'bitbucket';
        }

        if (str_contains($host, 'gitlab')) {
            return 'gitlab';
        }

        return 'github';
    }

    /**
     * Sphinx wants `/docs/`: a leading and a trailing slash, or just `/`.
     *
     * `.` and `..` are resolved here because `dirname('conf.py')` is `.`,
     * and a link carrying `/./` or `/docs/../` is a different URL to the
     * forge even where a browser would tidy it.
     */
    private static function normalisePath(string $path): string
    {
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return $segments === [] ? '/' : '/'.implode('/', $segments).'/';
    }
}
