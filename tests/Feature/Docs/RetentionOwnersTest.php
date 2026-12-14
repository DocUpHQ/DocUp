<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Docs\GeneratedBlocks;
use App\Docs\RetentionOwners;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 The data-protection page names the job that sweeps each retention class,
 * and it is the job the configuration names (RM-149, §8.22.8).
 *
 * The page described what `docup:retention:report` prints without saying what
 * it says, and named quarantined objects as swept by nothing after
 * `docup:purge` had taken them on. These fail on that page.
 */
final class RetentionOwnersTest extends TestCase
{
    private const string PAGE = 'docs/operator/docs/data-protection.md';

    #[Test]
    public function every_class_is_on_the_page_with_the_owner_the_configuration_names(): void
    {
        $page = $this->page();
        $retention = new Retention;

        foreach (RetentionClass::cases() as $class) {
            $owner = $retention->owner($class);
            $cell = $owner === null ? '**nothing**' : '`'.$owner.'`';

            $this->assertMatchesRegularExpression(
                '/^\| `'.preg_quote($class->value, '/').'` \|[^\n]*\| '.preg_quote($cell, '/').'/m',
                $page,
                $class->value.' is not on the page with its owner',
            );
        }
    }

    #[Test]
    public function the_page_names_as_unswept_exactly_the_classes_nothing_sweeps(): void
    {
        $page = $this->page();
        $unswept = (new Retention)->unsweptClasses();

        // The prose names the one class by its description; if the set changes, the sentence must too.
        $this->assertSame([RetentionClass::ManifestRevisions], $unswept, 'the unswept set changed: update data-protection.md\'s sentence about it');
        $this->assertStringContainsString('Today that is manifest revisions alone', (string) preg_replace('/\s+/', ' ', $page));
        $this->assertSame(1, substr_count($page, '**nothing** (see below)'));
        $this->assertStringNotContainsString('quarantined objects and', $page, 'RM-149: quarantined objects have an owner');
    }

    #[Test]
    public function the_map_is_rendered_from_the_configuration_not_written(): void
    {
        config()->set('retention.classes.quarantined_objects.owner', 'a-job-nobody-wrote');

        $this->assertStringContainsString('| `quarantined_objects` |', RetentionOwners::toMarkdown());
        $this->assertStringContainsString('`a-job-nobody-wrote`', RetentionOwners::toMarkdown());
    }

    #[Test]
    public function the_committed_block_is_current(): void
    {
        $page = $this->page();

        $this->assertSame(
            $page,
            GeneratedBlocks::replace($page, 'retention-owners', RetentionOwners::toMarkdown()),
            'run `php artisan docup:docs:render`',
        );
    }

    private function page(): string
    {
        return (string) file_get_contents(base_path(self::PAGE));
    }
}
