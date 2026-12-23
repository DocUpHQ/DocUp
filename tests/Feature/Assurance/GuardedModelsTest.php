<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A model that declares nothing fillable takes nothing by mass assignment.
 *
 * Three evidence models paired an empty Fillable list with `$guarded =
 * ['id']`, which Laravel reads as "everything but the id is fillable": the
 * hash-chain fields of an append-only ledger were open to fill() (RM-781,
 * B34-6).
 */
final class GuardedModelsTest extends TestCase
{
    public function test_an_empty_fillable_list_means_totally_guarded(): void
    {
        $checked = 0;
        $open = [];

        foreach ((new Finder)->files()->in(app_path('Models'))->name('*.php') as $file) {
            $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                continue;
            }

            $attributes = (new \ReflectionClass($class))->getAttributes(Fillable::class);

            if ($attributes === [] || $attributes[0]->getArguments() !== [[]]) {
                continue;
            }

            $checked++;

            /** @var Model $model */
            $model = new $class;

            if (! $model->totallyGuarded()) {
                $open[] = $class;
            }
        }

        $this->assertGreaterThanOrEqual(3, $checked);
        $this->assertSame([], $open, 'declares nothing fillable and still takes columns by mass assignment');
    }
}
