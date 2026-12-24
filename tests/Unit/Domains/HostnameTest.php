<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Domains;

use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Domains\Hostname;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AbuseCorpus;

/**
 * 🛑 §8.10.7's normalisation and confusable rejection.
 *
 * > "Hostnames MUST be normalised to lowercase punycode A-labels, and
 * > mixed-script or Unicode-confusable hostnames MUST be rejected."
 *
 * Normalisation is a correctness requirement before it is a tidiness one:
 * §8.10.5's uniqueness index is over the stored string, so two spellings of
 * one hostname that normalise differently are two proven claims on one name.
 */
final class HostnameTest extends TestCase
{
    /** Case, trailing dot and Unicode all collapse to one spelling. */
    public function test_one_hostname_has_one_spelling(): void
    {
        $this->assertSame('example.com', Hostname::normalise('Example.COM'));
        $this->assertSame('example.com', Hostname::normalise('example.com.'));
        $this->assertSame('example.com', Hostname::normalise('  EXAMPLE.com  '));
        $this->assertSame('xn--mnchen-3ya.de', Hostname::normalise('München.de'));
    }

    /**
     * 🛑 A Cyrillic `а` in a Latin label is refused.
     *
     * `аpple.com` is a different hostname that looks identical in an address
     * bar. An installation that issued a certificate for it would be handing
     * out a phishing origin with its own sign-in branding.
     */
    public function test_a_mixed_script_label_is_refused(): void
    {
        // §9.4's `host-004`: the Cyrillic-o homoglyph, refused at save.
        $this->assertSame('reject-at-save', AbuseCorpus::expect('host-004'));

        $this->assertRefused("\u{0430}pple.com", DomainRejection::HostConfusable);
    }

    /**
     * 🛑 And so is the same attack spelled in punycode.
     *
     * `xn--pple-43d.com` is already ASCII, so the script check never sees it
     * unless something decodes it first. A normaliser that only inspected
     * non-ASCII input would accept the attack in its encoded form, which is
     * the form an attacker would use once they discovered the check.
     */
    public function test_a_pre_encoded_confusable_is_refused(): void
    {
        // §9.4's `host-005`: the punycode spelling of the same attack, which
        // is the spelling an attacker uses once the first one is refused.
        $this->assertSame('reject-at-save', AbuseCorpus::expect('host-005'));

        $this->assertRefused('xn--pple-43d.com', DomainRejection::HostConfusable);
    }

    /**
     * 🛑 A label in one script that reads as ASCII is refused (RM-117).
     *
     * `аррӏе` is wholly Cyrillic, so the mixed-script check passes it; in an
     * address bar it is `apple`. §8.10.7 refuses confusables, not only
     * mixtures. The punycode spelling is the same attack and gets the same
     * answer.
     *
     * @param  string  $host  a hostname whose first label is a whole-script look-alike
     */
    #[DataProvider('wholeScriptConfusables')]
    public function test_a_whole_script_confusable_is_refused(string $host): void
    {
        $this->assertSame('reject-at-save', AbuseCorpus::expect('host-008'));

        $this->assertRefused($host, DomainRejection::HostConfusable);
    }

    /** The operator is told which hostname, and why. */
    public function test_a_whole_script_confusable_is_named_in_the_refusal(): void
    {
        $host = "\u{0430}\u{0440}\u{0440}\u{04CF}\u{0435}.com";

        try {
            Hostname::normalise($host);
        } catch (DomainRefused $refused) {
            $this->assertSame('domain.host_confusable: '.$host.' reads as an ASCII name', $refused->getMessage());

            return;
        }

        $this->fail('a whole-script confusable was accepted');
    }

    /** @return array<string, array{string}> */
    public static function wholeScriptConfusables(): array
    {
        return [
            'Cyrillic apple' => ["\u{0430}\u{0440}\u{0440}\u{04CF}\u{0435}.com"],
            'Cyrillic coco' => ["\u{0441}\u{043E}\u{0441}\u{043E}.example"],
            // ASCII is skipped, not asked: `-` has no double, and asking would let the label stand.
            'Cyrillic with a hyphen' => ["\u{0441}\u{043E}-\u{0441}\u{043E}.example"],
            'Cyrillic apple, pre-encoded' => [(string) idn_to_ascii("\u{0430}\u{0440}\u{0440}\u{04CF}\u{0435}", IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46).'.com'],
            'Latin dotless i' => ["\u{0131}bm.com"],
            'Latin script g' => ["\u{0261}it.example"],
            'Greek omicron' => ["\u{03BF}.example"],
        ];
    }

    /**
     * And real words stand: one character with no ASCII double is enough to
     * tell a label apart, which is what keeps this from refusing a language.
     *
     * @param  string  $host  a legitimate internationalised hostname
     * @param  string  $ascii  its expected A-label form
     */
    #[DataProvider('distinguishableLabels')]
    public function test_a_label_with_any_distinct_character_is_accepted(string $host, string $ascii): void
    {
        $this->assertSame($ascii, Hostname::normalise($host));
    }

    /** @return array<string, array{string, string}> */
    public static function distinguishableLabels(): array
    {
        $cases = [];

        foreach ([
            'Russian' => "\u{043F}\u{0440}\u{0438}\u{043C}\u{0435}\u{0440}.example",
            'Greek' => "\u{03C0}\u{03B1}\u{03C1}\u{03AC}\u{03B4}\u{03B5}\u{03B9}\u{03B3}\u{03BC}\u{03B1}.example",
            'German' => "b\u{00FC}cher.example",
            'Korean' => "\u{D55C}\u{AD6D}.example",
            'Hebrew' => "\u{05DE}\u{05D1}\u{05D7}\u{05DF}.example",
        ] as $name => $host) {
            $cases[$name] = [$host, (string) idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46)];
        }

        return $cases;
    }

    /**
     * Japanese is not mixed script, although it uses three.
     *
     * Han with kana is one writing system, and refusing it would exclude a
     * language rather than an attack.
     */
    public function test_japanese_is_accepted(): void
    {
        // Katakana alone.
        $this->assertSame('xn--tckyb3bweh.jp', Hostname::normalise("\u{30D7}\u{30ED}\u{30C8}\u{30B3}\u{30EB}.jp"));

        // Han alone.
        $this->assertSame('xn--wgv71a119e.jp', Hostname::normalise("\u{65E5}\u{672C}\u{8A9E}.jp"));

        // 🛑 And the mixture, which is the case the exemption exists for.
        $this->assertSame('xn--lckxb533yncb.jp', Hostname::normalise("\u{65E5}\u{672C}\u{30AB}\u{30BF}.jp"));

        // 🛑 Hiragana with katakana and no Han, as in すしバー: refused as a
        // mixture until RM-798 (B68-4).
        $this->assertStringStartsWith('xn--', Hostname::normalise("\u{3059}\u{3057}\u{30D0}\u{30FC}.jp"));
    }

    /**
     * 🛑 A label with a character that draws nothing is refused, in either
     * spelling. A zero-width joiner has no ASCII double, so it let a
     * look-alike through as `xn--80ak6aa92e818j` (RM-798, B17-13).
     *
     * @param  string  $host  a hostname whose first label holds an invisible joiner
     */
    #[DataProvider('invisibleCharacters')]
    public function test_a_label_with_an_invisible_character_is_refused(string $host, DomainRejection $reason): void
    {
        $this->assertSame('reject-at-save', AbuseCorpus::expect('host-009'));

        $this->assertRefused($host, $reason);
    }

    /** @return array<string, array{string, DomainRejection}> */
    public static function invisibleCharacters(): array
    {
        return [
            'a Cyrillic look-alike and a joiner' => ["\u{0430}\u{0440}\u{0440}\u{04CF}\u{0435}\u{200D}.com", DomainRejection::HostConfusable],
            'docs and a joiner' => ["docs\u{200D}.example", DomainRejection::HostConfusable],
            'the look-alike, pre-encoded' => ['xn--80ak6aa92e818j.com', DomainRejection::HostMalformed],
            'docs and a joiner, pre-encoded' => ['xn--docs-876a.example', DomainRejection::HostMalformed],
        ];
    }

    /** The shape rules: labels, lengths, characters. */
    public function test_a_malformed_hostname_is_refused(): void
    {
        foreach (['', '.', 'a..b', 'a_b.example.com', '-lead.example.com', 'trail-.example.com'] as $host) {
            $this->assertRefused($host, DomainRejection::HostMalformed);
        }
    }

    /** 🛑 Over 253 bytes is not a DNS name, and the column is 253. */
    public function test_an_overlong_hostname_is_refused(): void
    {
        $label = str_repeat('a', 63);
        $this->assertRefused(implode('.', [$label, $label, $label, $label, 'com']), DomainRejection::HostMalformed);
    }

    /**
     * §8.10.4's challenge name is expressible.
     *
     * A normaliser that refused a leading underscore could not describe the
     * very record the proof requires, which would be a rule that made the
     * feature undocumentable.
     */
    public function test_the_challenge_label_normalises(): void
    {
        $this->assertSame(
            '_docup-challenge.example.com',
            Hostname::normalise('_DOCUP-Challenge.Example.com'),
        );
    }

    /**
     * 🛑 The parent apexes a host could be claimed under, longest first, and
     * **not** including the host itself.
     *
     * The exclusion matters: a parent claim binds hosts *under* an apex, and
     * including the host would let a per-host claim be read as a parent
     * claim over itself.
     */
    public function test_parent_apexes_exclude_the_host_itself(): void
    {
        $this->assertSame(
            ['api.example.com', 'example.com', 'com'],
            Hostname::parentApexes('docs.api.example.com'),
        );

        $this->assertSame(['com'], Hostname::parentApexes('example.com'));
        $this->assertSame([], Hostname::parentApexes('localhost'));
    }

    /** The suffix test both the HSTS rule and the parent claim rely on. */
    public function test_is_under_covers_the_host_and_its_descendants(): void
    {
        $this->assertTrue(Hostname::isUnder('example.com', 'example.com'));
        $this->assertTrue(Hostname::isUnder('docs.example.com', 'example.com'));

        // 🛑 Not a prefix match: `notexample.com` is a different registrant.
        $this->assertFalse(Hostname::isUnder('notexample.com', 'example.com'));
        $this->assertFalse(Hostname::isUnder('example.com', 'docs.example.com'));
    }

    private function assertRefused(string $host, DomainRejection $expected): void
    {
        try {
            Hostname::normalise($host);
        } catch (DomainRefused $refused) {
            $this->assertSame($expected, $refused->rejection, 'wrong refusal for "'.$host.'"');

            return;
        }

        $this->fail('"'.$host.'" was accepted and should have been refused');
    }
}
