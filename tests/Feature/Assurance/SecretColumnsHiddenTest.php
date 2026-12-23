<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * 🛑 Every column classified `secret` is hidden by its model, so a model
 * serialised into a response, a page's props or a log carries none of them
 * (§9.1.4, §8.22.7).
 *
 * ApiToken's and Invitation's digests and User's two-step secret and recovery
 * codes were not, though every other secret-holding model hid its own
 * (RM-781, B34-4). The classification already says which columns are
 * secret, so this reads it rather than a list somebody has to remember.
 */
final class SecretColumnsHiddenTest extends TestCase
{
    public function test_every_secret_column_is_hidden_by_its_model(): void
    {
        $secret = [];

        foreach (DB::table('data_class_annotations')->where('classification', 'secret')->get(['table_name', 'column_name']) as $row) {
            $secret[(string) $row->table_name][] = (string) $row->column_name;
        }

        $this->assertNotSame([], $secret, 'no column is classified secret, so this checked nothing');

        $exposed = [];
        $checked = 0;

        foreach ((new Finder)->files()->in(app_path('Models'))->name('*.php') as $file) {
            $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());

            if (! class_exists($class) || ! is_subclass_of($class, Model::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }

            /** @var Model $model */
            $model = new $class;

            foreach ($secret[$model->getTable()] ?? [] as $column) {
                $checked++;

                if (! in_array($column, $model->getHidden(), true)) {
                    $exposed[] = $class.'::'.$column;
                }
            }
        }

        $this->assertGreaterThan(0, $checked);
        $this->assertSame([], $exposed, 'classified secret and not hidden by the model, so serialising it leaks it');
    }
}
