<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Search\EngineCapability;
use App\Search\EngineLimits;
use App\Search\Engines\MeilisearchEngine;
use App\Search\Engines\MysqlFulltextEngine;
use App\Search\SearchDriver;
use App\Search\SearchTransport;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * §9.5.2: the search page's copy that PHP builds comes from the message files
 * too (RM-71).
 *
 * `MessageFilesTest` reads templates. It cannot see a sentence a PHP class
 * writes and a page then prints, so these assertions are the check for the
 * capability matrix and §8.16.2's illustrations.
 */
final class SearchCopyLocaleTest extends TestCase
{
    /**
     * 🛑 The English is the wording the API has always returned.
     *
     * The API carries the same payload, so a word changed here is a change
     * to what an API consumer reads. This pins it.
     */
    #[Test]
    public function the_english_illustrations_keep_their_wording(): void
    {
        $illustrations = $this->limits()->illustrations();

        $this->assertSame('no results', $illustrations[0]['outcome']);
        $this->assertSame("two characters, and this server's minimum indexed token is 3", $illustrations[0]['why']);
        $this->assertSame("a stopword in docup.stopwords, this server's configured list of 36", $illustrations[1]['why']);
        $this->assertSame('a misspelling, and this engine has no typo tolerance', $illustrations[2]['why']);
        $this->assertSame('does not match deploy', $illustrations[3]['outcome']);
        $this->assertSame(
            'three characters clears the minimum, so a common term matches half the corpus (measured at 200,000 sections, ADR 0004)',
            $illustrations[4]['why'],
        );
        $this->assertSame('Typo tolerance', EngineCapability::TypoTolerance->label());

        $notes = array_column(app(MysqlFulltextEngine::class)->capabilities()->rows(), 'note', 'capability');

        $this->assertSame('A misspelling returns nothing. InnoDB matches whole words against an exact index (§8.16.2).', $notes['typo_tolerance']);
        $this->assertSame('Terms are ANDed; how near they are does not affect the score. An exact phrase is the way to ask for adjacency.', $notes['proximity']);
        $this->assertSame('A word matches only itself: `deploying` does not match `deploy` (§8.16.2).', $notes['stemming']);
        $this->assertStringStartsWith('Boolean-mode prefix matching exists in MySQL but is not offered', $notes['prefix']);
    }

    /** Every illustration, label and note changes with the locale. */
    #[Test]
    public function the_french_locale_translates_the_capabilities_and_the_illustrations(): void
    {
        $english = $this->limits()->illustrations();
        $englishRows = app(MysqlFulltextEngine::class)->capabilities()->rows();

        app()->setLocale('fr');

        $french = $this->limits()->illustrations();

        foreach ($french as $index => $illustration) {
            $this->assertSame($english[$index]['term'], $illustration['term'], 'a search term is not copy');
            $this->assertNotSame($english[$index]['why'], $illustration['why'], "illustration {$index} is still English");
        }

        $this->assertSame('deux caractères, et le plus petit jeton indexé par ce serveur est de 3', $french[0]['why']);
        $this->assertSame('Tolérance aux fautes de frappe', EngineCapability::TypoTolerance->label());

        foreach (app(MysqlFulltextEngine::class)->capabilities()->rows() as $index => $row) {
            $this->assertNotSame($englishRows[$index]['label'], $row['label'], "{$row['capability']}'s label is still English");

            if ($row['note'] !== '') {
                $this->assertNotSame($englishRows[$index]['note'], $row['note'], "{$row['capability']}'s note is still English");
            }
        }
    }

    /**
     * 🛑 Every outcome, in order, and which are read from this server.
     *
     * The first four are derived from the live server, and the fifth is ADR
     * 0004's measurement. A dropped `live` flag would present a measurement
     * as if it had just been re-run.
     */
    #[Test]
    public function every_illustration_has_its_outcome_and_says_whether_it_is_live(): void
    {
        $illustrations = $this->limits()->illustrations();

        $this->assertSame(
            ['no results', 'no results', 'no results', 'does not match deploy', 'about 100,000 results'],
            array_column($illustrations, 'outcome'),
        );
        $this->assertSame([true, true, true, true, false], array_column($illustrations, 'live'));
        $this->assertSame(['go', 'the', 'authentcation', 'deploying', 'api'], array_column($illustrations, 'term'));
    }

    /**
     * The other branch of each illustration.
     *
     * The minimum token size is exactly 2 here, the boundary at which a
     * two-character term starts to match.
     */
    #[Test]
    public function a_server_with_the_other_settings_gets_the_other_sentences(): void
    {
        $illustrations = (new EngineLimits(
            driver: SearchDriver::Meilisearch,
            minTokenSize: 2,
            maxTokenSize: 84,
            stopwordCount: 12,
            stemming: true,
            typoTolerance: true,
        ))->illustrations();

        $this->assertSame('results', $illustrations[0]['outcome']);
        $this->assertSame(
            "this server's minimum indexed token has been lowered to 2, so two-character terms do match",
            $illustrations[0]['why'],
        );
        $this->assertSame('a stopword; this server has 12 of them', $illustrations[1]['why']);
        $this->assertSame('this engine tolerates typos, so a misspelling still matches', $illustrations[2]['why']);
        $this->assertSame('matches deploy', $illustrations[3]['outcome']);
        $this->assertSame('this engine stems, so the two share a root', $illustrations[3]['why']);
        $this->assertSame('this engine does not stem: a word matches only itself', $this->limits()->illustrations()[3]['why']);
        $this->assertSame('a misspelling, and this engine has no typo tolerance', $this->limits()->illustrations()[2]['why']);
    }

    /** The second engine's notes come from the message files too. */
    #[Test]
    public function the_meilisearch_notes_come_from_the_message_files(): void
    {
        $engine = new MeilisearchEngine($this->createStub(SearchTransport::class));
        $notes = array_column($engine->capabilities()->rows(), 'note', 'capability');

        $this->assertSame(
            'Applied by the engine to the last word of a query, as Meilisearch does by default. There is no prefix OPERATOR, '
                .'because §8.16.12 fixes one syntax for every driver and the default engine has none.',
            $notes[EngineCapability::Prefix->value],
        );
        $this->assertStringStartsWith('No stemming. Meilisearch tolerates typos', $notes[EngineCapability::Stemming->value]);

        app()->setLocale('fr');
        $french = array_column($engine->capabilities()->rows(), 'note', 'capability');

        $this->assertStringStartsWith('Appliquée par le moteur', $french[EngineCapability::Prefix->value]);
        $this->assertStringStartsWith('Pas de racinisation.', $french[EngineCapability::Stemming->value]);
    }

    private function limits(): EngineLimits
    {
        return new EngineLimits(
            driver: SearchDriver::MysqlFulltext,
            minTokenSize: 3,
            maxTokenSize: 84,
            stopwordCount: 36,
            stemming: false,
            typoTolerance: false,
            stopwordTable: 'docup.stopwords',
        );
    }
}
