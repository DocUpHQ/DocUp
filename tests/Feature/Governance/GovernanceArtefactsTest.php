<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Governance;

use App\Operations\ReleaseLine;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Feature\Docs\RunbookTest;
use Tests\TestCase;

/**
 * 🛑 §15.6's governance set, as tests.
 *
 * > "Apache-2.0, DCO, a trademark policy covering name, logo and forks, SPDX
 * > headers, a generated `NOTICE`, `CODEOWNERS`, triage SLAs, `main` always
 * > releasable, release cadence and a stated support window (every enterprise
 * > evaluator asks), a two-minor deprecation rule for all three public
 * > contracts (§8.1.11), signed tags, a security-release process (embargo,
 * > private fork, coordinated disclosure, CVE issuance) and a backport policy."
 *
 * Thirteen items, and the ones that go missing are never the licence. They are
 * the figures — the support window, the triage days, the backport conditions —
 * because a figure is the part somebody is tempted to leave until it is
 * decided, and "we support recent versions" reads fine in a file nobody
 * measures.
 *
 * The assertions are about **substance, not wording**, for the reason
 * {@see RunbookTest} gives: prose has no other gate on it,
 * and a test that pinned sentences would be rewritten by whoever improved the
 * page and would then guard nothing.
 */
final class GovernanceArtefactsTest extends TestCase
{
    /** Every file §15.6 names, present. */
    public function test_the_governance_set_is_complete(): void
    {
        foreach ([
            'LICENSE' => 'Apache-2.0 (§15.6)',
            'NOTICE' => 'Apache §4(d) attribution',
            'CONTRIBUTING.md' => 'the DCO and the contribution terms',
            'SECURITY.md' => 'the vulnerability-reporting route',
            'TRADEMARKS.md' => 'name, logo and forks',
            'GOVERNANCE.md' => 'the figures an evaluator asks for',
            '.github/CODEOWNERS' => 'who should read a change to the gates',
        ] as $file => $what) {
            $this->assertFileExists(base_path($file), "§15.6 requires {$what}");
        }
    }

    /**
     * 🛑 The figures, which are the part that goes missing.
     *
     * "Every enterprise evaluator asks" is §15.6's own aside about the support
     * window, and it is the reason this is a test: an answer that lives in a
     * maintainer's head is not an answer an evaluator can read.
     */
    public function test_governance_states_the_support_window_and_the_cadence_in_figures(): void
    {
        $page = $this->governance();

        $this->assertStringContainsStringIgnoringCase('supported versions', $page);
        $this->assertStringContainsStringIgnoringCase('previous minor', $page);
        $this->assertStringContainsStringIgnoringCase('cadence', $page);

        // Triage in working days, per item, not "promptly".
        $this->assertStringContainsStringIgnoringCase('working days', $page);

        /*
         * The window has to be the SAME two minors as the rest of the product,
         * and the page has to say why: the supported upgrade jump is two
         * minors, the expand/contract rule holds a removed column for two
         * minors so a rollback works, and the contracts deprecate over two
         * minors. A shorter window strands an installation that followed the
         * documented upgrade path.
         */
        $this->assertStringContainsStringIgnoringCase('two minors', $page);
        $this->assertStringContainsStringIgnoringCase('expand/contract', $page);
    }

    /** §8.1.11's three contracts, each named, with the two-minor rule. */
    public function test_governance_names_all_three_public_contracts(): void
    {
        $page = $this->governance();

        $this->assertStringContainsString('.docup.yaml', $page);
        $this->assertStringContainsString('/_/addons', $page);
        $this->assertStringContainsStringIgnoringCase('API v3', $page);

        /*
         * 🛑 The addons payload is the one that gets left off, and §8.1.11 says
         * why in as many words: it "becomes a de-facto public API the moment
         * anyone writes a custom theme; versioning it later is not possible".
         */
        $this->assertStringContainsStringIgnoringCase('two-minor', $page);
    }

    /** §15.6's security-release process: embargo, private fork, disclosure, CVE. */
    public function test_governance_sets_out_the_security_release_process(): void
    {
        $page = $this->governance();

        foreach (['embargo', 'private fork', 'CVE', 'backport'] as $step) {
            $this->assertStringContainsStringIgnoringCase(
                $step,
                $page,
                "§15.6 names {$step} as part of the security-release process",
            );
        }

        /*
         * 🛑 The private fork is the step that gets skipped under pressure and
         * the one that cannot be: the fix IS the exploit, so a public commit
         * titled "reject the path before the cache lookup" tells a reader what
         * to try against every installation that has not upgraded.
         */
        $this->assertStringContainsStringIgnoringCase('the fix is also the exploit', $page);
    }

    /**
     * 🛑 §15.6's "signed tags", and the exit criterion's attestation.
     *
     * The exit criterion was amended in place (§1.1) from
     * `cosign verify-attestation` to `cosign verify-blob-attestation`, because
     * the OCI command attaches to an image in a registry by digest and §11's
     * deployment profile publishes no image. The requirement the criterion was
     * expressing — provenance is an **attestation** with a predicate type, not
     * merely a detached signature, and it verifies in the release run — is
     * what this asserts.
     */
    public function test_the_release_workflow_attests_and_verifies_its_own_provenance(): void
    {
        $workflow = (string) file_get_contents(base_path('.github/workflows/release.yml'));

        $this->assertStringContainsString('cosign attest-blob', $workflow, 'a signature is not provenance');
        $this->assertStringContainsString('cosign verify-blob-attestation', $workflow, 'an unverified attestation is worse than none, because it is the thing a policy engine was going to trust');

        // Both predicate types, because an SBOM attested under the wrong one
        // is a claim no policy rule will ever find.
        $this->assertStringContainsString('cyclonedx', $workflow);
        $this->assertStringContainsString('spdx', $workflow);

        /*
         * 🛑 `--type` on the VERIFY side is the assertion that matters.
         * Without it the command checks the envelope and ignores what the
         * envelope claims, so a wrong predicate type would pass here and
         * surface months later as a policy rule that silently matches nothing.
         */
        $verify = substr($workflow, (int) strpos($workflow, 'cosign verify-blob-attestation'));
        $this->assertStringContainsString('--type', substr($verify, 0, 400));

        // And the signature half is still there: the two answer different
        // questions and an evaluator will ask both.
        $this->assertStringContainsString('cosign sign-blob', $workflow);
        $this->assertStringContainsString('cosign verify-blob', $workflow);
    }

    /**
     * 🛑 The restore drill covers every release, not just every branch push.
     *
     * §15.2 is blunt about why the drill exists — "a backup nobody has
     * restored is not a backup" — and Phase 36's exit criterion says it
     * "proves it on every release". It did not. The drill lives in `gate.yml`,
     * which triggered on `main` and on pull requests; `release.yml` triggers
     * on `v*` tags and contains no drill. A tag can be pushed at any commit,
     * and concurrency cancellation means a `main` gate can be abandoned
     * mid-run — so a release could be cut from a commit whose backup format
     * nothing had ever restored.
     *
     * Both halves are asserted here because the two workflows have to agree
     * about what a release is, and nothing else makes them.
     */
    public function test_a_release_tag_runs_the_restore_drill(): void
    {
        $gate = (string) file_get_contents(base_path('.github/workflows/gate.yml'));

        // The drill is here, and it is the real commands rather than a mock.
        $this->assertStringContainsString('restore-drill:', $gate);
        $this->assertStringContainsString('docup:restore', $gate);

        /** @var array{on: array<string, mixed>} $gateWorkflow */
        $gateWorkflow = Yaml::parse($gate);

        /** @var array{jobs: array<string, array<string, mixed>>} $release */
        $release = Yaml::parseFile(base_path('.github/workflows/release.yml'));

        /*
         * 🛑 Since CI-03 the release CALLS the gate and publishing
         * needs it. Until then both workflows triggered on `v*` and ran side by
         * side, which is what this test asserted, and the release published in
         * forty seconds while the drill was still restoring. Agreeing on a
         * trigger is not the same as waiting.
         */
        $this->assertArrayHasKey('workflow_call', $gateWorkflow['on'], 'the gate cannot be called by the release');
        $this->assertSame('./.github/workflows/gate.yml', $release['jobs']['gate']['uses'] ?? null);
        $this->assertContains('gate', (array) ($release['jobs']['publish']['needs'] ?? []), 'publishing does not wait for the drill');

        // And the gate does not ALSO run on the tag by itself: two runs of one
        // concurrency group cancel each other, and the cancelled one could be
        // the release's.
        /** @var array{push?: array{tags?: list<string>}} $on */
        $on = $gateWorkflow['on'];
        $this->assertArrayNotHasKey('tags', $on['push'] ?? [], 'the gate runs twice on a tag');
    }

    /**
     * 🛑 A finder who cannot use GitHub has a second way to reach us (RM-161).
     *
     * SECURITY.md sent them to `security.txt`, whose only contact was the same
     * GitHub form. The address has to be in both, and be the same one.
     */
    public function test_a_finder_has_a_contact_that_is_not_github(): void
    {
        $txt = (string) file_get_contents(base_path('public/.well-known/security.txt'));

        preg_match('/^Contact: mailto:(\S+@\S+)$/m', $txt, $contact);
        $address = $contact[1] ?? null;

        $this->assertNotNull($address, 'security.txt names no e-mail address');
        $this->assertStringContainsString($address, (string) file_get_contents(base_path('SECURITY.md')));
    }

    /**
     * 🛑 Every file SECURITY.md links to is in the repository (RM-27).
     *
     * It used to send a researcher to a threat model in a private document.
     */
    public function test_the_security_policy_links_only_to_what_is_here(): void
    {
        $policy = (string) file_get_contents(base_path('SECURITY.md'));

        preg_match_all('/\]\((?!https?:)([^)#]+)/', $policy, $links);

        $this->assertGreaterThanOrEqual(5, count($links[1]));

        foreach ($links[1] as $link) {
            $this->assertFileExists(base_path($link), "SECURITY.md links to {$link}");
        }

        $this->assertStringNotContainsStringIgnoringCase('specification', $policy);
    }

    /**
     * 🛑 §9.3.1 and §9.4 (RM-31, RM-72, RM-86): no public text claims an ASVS
     * level, a penetration test or an independent review.
     *
     * None has happened. The places a reader would look for the claim must say
     * so, and no other page may say the opposite.
     */
    public function test_no_public_text_claims_an_independent_assessment(): void
    {
        foreach (['SECURITY.md', 'docs/operator/docs/asvs.md', 'docs/operator/docs/assurance.md'] as $page) {
            $this->assertMatchesRegularExpression(
                '/(?:nobody|no) independent/i',
                (string) file_get_contents(base_path($page)),
                "{$page} no longer says that nobody independent has assessed DocUp",
            );
        }

        $claims = '/\b(?:ASVS[^.|]{0,40}\b(?:compliant|conformant|certified|verified)|(?:meets|complies with|certified to|conforms to)[^.|]{0,40}\bASVS'
            .'|(?:been|is|was|independently|professionally) (?:penetration|pen)[- ]tested|independently (?:audited|reviewed|assessed|verified))\b/i';

        $pages = [base_path('README.md'), base_path('SECURITY.md'), base_path('GOVERNANCE.md'), base_path('CONTRIBUTING.md')];

        foreach (File::allFiles(base_path('docs')) as $file) {
            if ($file->getExtension() === 'md') {
                $pages[] = $file->getPathname();
            }
        }

        foreach ($pages as $page) {
            $text = (string) preg_replace('/\s+/', ' ', (string) file_get_contents($page));

            $this->assertSame(0, preg_match($claims, $text, $found), basename($page).' claims: '.($found[0] ?? ''));
        }

        // The pattern itself has to be able to fail.
        foreach (['DocUp is ASVS Level 2 compliant', 'DocUp meets OWASP ASVS Level 2', 'It has been penetration tested', 'independently audited'] as $claim) {
            $this->assertSame(1, preg_match($claims, $claim), $claim);
        }
    }

    /**
     * 🛑 CONTRIBUTING must not send a contributor to a file that is not here.
     *
     * The specification, the build log and the ADRs are maintainer-held and
     * excluded by `.gitignore`. CONTRIBUTING used to open by telling every
     * contributor to read `_docs/01-CORE-SPECIFICATION.md` first, which is an
     * instruction nobody who clones this repository can follow — and it was
     * the FIRST thing they were asked to do.
     */
    public function test_contributing_does_not_send_a_contributor_to_an_absent_document(): void
    {
        $contributing = (string) file_get_contents(base_path('CONTRIBUTING.md'));

        // It says so plainly rather than implying it.
        $this->assertStringContainsStringIgnoringCase('not in this repository', $contributing);

        /*
         * And it points at what IS here: the architecture tests (the
         * invariants, executable), the guides, and the abuse corpus with its
         * README, which is the closest thing in the repository to the threat
         * model and better reading than one because every entry is a test.
         */
        foreach (['tests/Arch', 'docs/', 'AbuseCorpus'] as $present) {
            $this->assertStringContainsString($present, $contributing);
            $this->assertTrue(
                file_exists(base_path(rtrim($present, '/'))) || file_exists(base_path('tests/Fixtures/'.$present)),
                "CONTRIBUTING points at {$present} and it is not there",
            );
        }
    }

    /**
     * 🛑 A release tag must name the release its tree's RELEASE file names
     * (RM-261).
     *
     * `docup:upgrade` takes its stamp from that file, so the file is what makes
     * a checked-out tag upgradeable. The check is run here, not just read:
     * against a file this test writes, with the one tag that must pass and
     * three that must not.
     */
    public function test_a_release_tag_must_match_the_trees_release_file(): void
    {
        $release = (string) file_get_contents(base_path('.github/workflows/release.yml'));

        $this->assertStringContainsString('php .github/scripts/release-stamp.php "$TAG"', $release, 'the release workflow runs the check');
        // The tag the build job validated (CI-09), through the environment,
        // never interpolated into the script.
        $this->assertStringContainsString('TAG: ${{ steps.version.outputs.tag }}', $release, 'the validated tag arrives through the environment');

        $file = sys_get_temp_dir().'/docup-release-'.bin2hex(random_bytes(6));

        try {
            file_put_contents($file, "1.4.0\n");
            $this->assertSame(0, $this->releaseStamp('v1.4.0', $file), 'the tag the file names');
            $this->assertSame(1, $this->releaseStamp('v1.5.0', $file), 'a tag the file does not name');
            $this->assertSame(1, $this->releaseStamp('nightly', $file), 'a tag that is not a release');

            file_put_contents($file, ReleaseLine::UNRELEASED."\n");
            $this->assertSame(1, $this->releaseStamp('v1.4.0', $file), 'a tree that is not a release');
        } finally {
            unlink($file);
        }

        /*
         * And this tree is one or the other. A value that is neither would be
         * refused by `docup:upgrade` with a reason nobody intended.
         */
        $written = trim((string) file_get_contents(base_path('RELEASE')));

        $this->assertTrue(
            $written === ReleaseLine::UNRELEASED || ReleaseLine::tryParse($written) !== null,
            'RELEASE must say "'.ReleaseLine::UNRELEASED.'" or name a release, and it says: '.$written,
        );
    }

    /** The exit code of `.github/scripts/release-stamp.php` for a tag and a RELEASE file. */
    private function releaseStamp(string $tag, string $file): int
    {
        return (int) Process::path(base_path())
            ->run([PHP_BINARY, '.github/scripts/release-stamp.php', $tag, $file])
            ->exitCode();
    }

    private function governance(): string
    {
        $path = base_path('GOVERNANCE.md');

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
