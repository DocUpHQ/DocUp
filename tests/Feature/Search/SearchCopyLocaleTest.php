<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Search\EngineCapability;
use App\Search\EngineLimits;
use App\Search\Engines\MysqlFulltextEngine;
use App\Search\SearchDriver;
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
