<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Builds\Toolchain\ToolchainPlan;
use App\Composition\SinglePass\GeneratedComposition;
use App\Config\ConfigParser;
use App\Config\HtmlContext;
use App\Source\Provider;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Builds\GeneratorConformanceTest;

/**
 * 🛑 §8.4.7: "The system MUST inject `html_context` equivalents so 'Edit
 * this page' links work, **per component mount**."
 *
 * These pin where a link points: the build variables every preset spells in
 * its own vocabulary. That a generator renders the link from them is
 * {@see GeneratorConformanceTest}'s, in the real sandbox with the shipped
 * images.
 *
 * Each case goes through `ToolchainPlan::resolve()`, because that is where
 * the context is placed (RM-244). The pipeline used to place it from the
 * declared configuration alone, before the preset had found the file: a
 * component below the repository root, or a repository that let the preset
 * find `docs/conf.py`, linked every page to a file that does not exist.
 */
final class EditLinkContextTest extends TestCase
{
    private const CLONE_URL = 'https://github.com/docup/fixture.git';

    /** The common case: nothing declared, and the component in a subdirectory. */
    public function test_an_inferred_configuration_below_the_source_path_is_where_links_point(): void
    {
        $environment = $this->environment("version: 2\ntoolchain: sphinx\n", 'docs-site', ['docs/conf.py', 'docs/index.rst']);

        $this->assertSame('/docs-site/docs/', $environment['DOCUP_CONF_PATH']);
        $this->assertSame('https://github.com/docup/fixture', $environment['DOCUP_VCS_URL']);
        $this->assertSame('https://github.com/docup/fixture/edit/main/{path}', $environment['DOCUP_EDIT_URL_TEMPLATE']);
        $this->assertSame(
            'https://github.com/docup/fixture/edit/main/docs-site/docs/{path}',
            $environment['DOCUP_CONF_EDIT_URL_TEMPLATE'],
        );
    }

    public function test_a_declared_configuration_is_where_links_point(): void
    {
        $environment = $this->environment(
            "version: 2\ntoolchain: sphinx\nsphinx:\n  configuration: source/conf.py\n",
            '',
            ['source/conf.py', 'conf.py'],
        );

        $this->assertSame('/source/', $environment['DOCUP_CONF_PATH']);
    }

    /** `dirname('mkdocs.yml')` is `.`, which must not reach a URL as `/./`. */
    public function test_a_configuration_at_the_component_root_is_the_source_path(): void
    {
        $environment = $this->environment("version: 2\ntoolchain: mkdocs\n", 'handbook/', ['mkdocs.yml', 'docs/index.md']);

        $this->assertSame('/handbook/', $environment['DOCUP_CONF_PATH']);
        $this->assertSame(
            'https://github.com/docup/fixture/edit/main/handbook/{path}',
            $environment['DOCUP_CONF_EDIT_URL_TEMPLATE'],
        );
    }

    /** §8.4.4: `build.commands` has no configuration, so links start at the component. */
    public function test_build_commands_link_from_the_component_directory(): void
    {
        $environment = $this->environment("version: 2\nbuild:\n  commands:\n    - make html\n", 'manual', ['Makefile']);

        $this->assertSame('/manual/', $environment['DOCUP_CONF_PATH']);
    }

    /**
     * 🛑 The class's promise: "Userinfo is stripped from the clone URL before
     * anything is derived from it." An edit link is rendered into every page
     * of a published site, so a credential here is a credential published.
     */
    public function test_a_credential_in_the_clone_url_reaches_no_variable(): void
    {
        $environment = $this->environment(
            "version: 2\ntoolchain: mkdocs\n",
            '',
            ['mkdocs.yml'],
            'https://ci-reader:example-credential@github.com/docup/fixture.git',
        );

        foreach ($environment as $name => $value) {
            $this->assertStringNotContainsString('example-credential', $value, $name.' carries the clone URL\'s password');
            $this->assertStringNotContainsString('ci-reader', $value, $name.' carries the clone URL\'s user');
        }

        $this->assertSame('https://github.com/docup/fixture', $environment['DOCUP_VCS_URL']);
    }

    /** An `scp`-style remote is not a URL, and a nested group is one owner. */
    public function test_an_ssh_remote_on_a_self_hosted_forge_becomes_its_web_address(): void
    {
        $environment = $this->environment(
            "version: 2\ntoolchain: mkdocs\n",
            '',
            ['mkdocs.yml'],
            'git@gitlab.example.org:platform/docs/handbook.git',
        );

        $this->assertSame('gitlab', $environment['DOCUP_VCS_PROVIDER']);
        $this->assertSame('gitlab.example.org', $environment['DOCUP_VCS_HOST']);
        $this->assertSame('platform/docs', $environment['DOCUP_VCS_OWNER']);
        $this->assertSame('https://gitlab.example.org/platform/docs/handbook', $environment['DOCUP_VCS_URL']);
    }

    /** Bitbucket edits through a query string, so `{path}` is not the last thing in its template. */
    public function test_bitbucket_edits_through_its_own_url_shape(): void
    {
        $environment = $this->environment(
            "version: 2\ntoolchain: mdbook\n",
            'book',
            ['book.toml'],
            'https://bitbucket.org/docup/fixture.git',
        );

        $this->assertSame('https://bitbucket.org/docup/fixture/src/main/{path}?mode=edit', $environment['DOCUP_EDIT_URL_TEMPLATE']);
        $this->assertSame(
            'https://bitbucket.org/docup/fixture/src/main/book/{path}?mode=edit',
            $environment['DOCUP_CONF_EDIT_URL_TEMPLATE'],
        );
    }

    /**
     * 🛑 RM-602 (§8.4.7): each forge's own edit form, a port kept, and every
     * segment of the ref escaped. The link dropped a port, used `/edit/` on
     * Gitea and Forgejo (a 404), Bitbucket Cloud's form for Data Center, and
     * cut a branch named `fix#12` at the `#`.
     */
    public function test_each_forge_gets_its_own_edit_link(): void
    {
        $cases = [
            [Provider::GitHub, 'https://github.com/acme/docs.git', 'main', 'https://github.com/acme/docs/edit/main/{path}'],
            [Provider::GitLab, 'https://gitlab.com/acme/docs.git', 'main', 'https://gitlab.com/acme/docs/-/edit/main/{path}'],
            [Provider::Gitea, 'https://git.corp.example:3000/docs/handbook.git', 'main', 'https://git.corp.example:3000/docs/handbook/_edit/main/{path}'],
            [Provider::Forgejo, 'https://codeberg.org/acme/docs.git', 'release/1.0', 'https://codeberg.org/acme/docs/_edit/release/1.0/{path}'],
            [Provider::BitbucketCloud, 'https://bitbucket.org/acme/docs.git', 'main', 'https://bitbucket.org/acme/docs/src/main/{path}?mode=edit'],
            [Provider::BitbucketServer, 'https://git.corp.example/scm/DOC/handbook.git', 'main', 'https://git.corp.example/projects/DOC/repos/handbook/browse/{path}?at=main'],
            [Provider::GitHub, 'https://github.com/acme/docs.git', 'fix#12', 'https://github.com/acme/docs/edit/fix%2312/{path}'],
            [Provider::Generic, 'https://git.corp.example/acme/docs.git', 'main', ''],
        ];

        foreach ($cases as [$forge, $url, $ref, $expected]) {
            $this->assertSame($expected, HtmlContext::fromCloneUrl($url, $ref, $forge)->editUrlTemplate(), $forge->value.' '.$url.' @ '.$ref);
        }
    }

    /**
     * A clone URL that names no owner has no edit page to link to, and the
     * presets inject nothing when the template is empty. A half-filled
     * context would render `https://github.com///blob/...` on every page.
     */
    public function test_a_clone_url_with_no_owner_yields_no_link(): void
    {
        $environment = $this->environment("version: 2\ntoolchain: mkdocs\n", '', ['mkdocs.yml'], 'https://git.example.org/handbook.git');

        $this->assertSame('', $environment['DOCUP_VCS_URL']);
        $this->assertSame('', $environment['DOCUP_EDIT_URL_TEMPLATE']);
        $this->assertSame('', $environment['DOCUP_CONF_EDIT_URL_TEMPLATE']);
    }

    /**
     * §8.7.12's single pass reads checkouts from several repositories under
     * one root, so the primary repository's link is wrong for every other
     * repository's pages. No link rather than a wrong one, until each
     * source's own repository reaches the generated playbook.
     */
    public function test_a_single_pass_build_links_no_page_to_the_primary_repository(): void
    {
        $environment = ToolchainPlan::resolve(
            config: ConfigParser::parse("version: 2\ntoolchain: antora\n", '.docup.yaml'),
            sourcePath: '',
            presentFiles: ['antora-playbook.yml'],
            htmlContext: HtmlContext::fromCloneUrl(self::CLONE_URL, 'main'),
        )->composedWith(new GeneratedComposition('docup-playbook.yml', "site: {}\n"))->environment();

        foreach (['DOCUP_VCS_OWNER', 'DOCUP_VCS_REPOSITORY', 'DOCUP_VCS_URL', 'DOCUP_EDIT_URL_TEMPLATE', 'DOCUP_CONF_EDIT_URL_TEMPLATE'] as $name) {
            $this->assertSame('', $environment[$name], $name.' names the primary repository in a composed build');
        }
    }

    /**
     * @param  list<string>  $presentFiles  relative to `$sourcePath`
     * @return array<string, string>
     */
    private function environment(
        string $yaml,
        string $sourcePath,
        array $presentFiles,
        string $cloneUrl = self::CLONE_URL,
    ): array {
        return ToolchainPlan::resolve(
            config: ConfigParser::parse($yaml, '.docup.yaml'),
            sourcePath: $sourcePath,
            presentFiles: $presentFiles,
            htmlContext: HtmlContext::fromCloneUrl($cloneUrl, 'main'),
        )->environment();
    }
}
