<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Two tables whose comments promised an architecture test that did not exist
 * (Phase 45, RM-231, P40-F21).
 *
 * `RoleResolver` and `MfaEnforcement` said a test made `RoleResolver` the sole
 * reader of `role_assignments`; eight classes read it and no test looked.
 * `ProjectVersionManifest` said the architecture tests kept raw manifest
 * writes out of the tree; none did. A claim of a control that is not there
 * is worse than no claim, because the next reader stops looking. So the
 * claims now name this file, and this file is the control.
 */
final class ConfinedTablesTest extends TestCase
{
    /**
     * Every class that reads or writes `role_assignments`, and why each may.
     *
     * `RoleResolver` answers "what may this person do here". The others each
     * ask a question it does not answer: who holds a role (the three owner
     * lookups, the grant list, the simulator's subjects), whether a new
     * assignment breaks separation of duty, and the registry that writes the
     * rows. A ninth reader is a second permission resolver in waiting, and
     * the first thing one gets wrong is the installation scope's NULL
     * `scope_id`, which a `WHERE scope_id = ?` silently filters away. So a new
     * one is added here, on purpose, or not at all.
     */
    private const array ROLE_TABLE_READERS = [
        'app/Auth/InstallationOwners.php',
        'app/Auth/RoleAssignments.php',
        'app/Auth/RoleGrants.php',
        'app/Auth/RoleResolver.php',
        'app/Auth/SeparationOfDuty.php',
        'app/Builds/ProjectOwners.php',
        'app/Domains/OrganisationOwners.php',
        'app/Http/Controllers/PolicySimulatorController.php',
    ];

    public function test_only_the_named_classes_read_role_assignments(): void
    {
        $readers = [];

        foreach ($this->applicationFiles() as $relative => $code) {
            if ($relative === 'app/Models/RoleAssignment.php') {
                continue; // the model names its own table
            }

            $sql = preg_match('/(?:table|join|leftJoin|rightJoin|from)\(\s*[\'"]role_assignments\b|(?:FROM|JOIN|INTO|UPDATE)\s+`?role_assignments\b/i', $code) === 1;
            $eloquent = preg_match('/\bRoleAssignment::(?!class\b)\w+\s*\(/', $code) === 1;

            if ($sql || $eloquent) {
                $readers[] = $relative;
            }
        }

        sort($readers);

        $this->assertSame(self::ROLE_TABLE_READERS, $readers, 'a class reads role_assignments that this test does not name, or a named one stopped');
    }

    /**
     * 🛑 §10.4: a stored manifest never changes, and the model's `updating`
     * guard is the control. A query-builder or raw-SQL update, or an Eloquent
     * mass update, never fires a model event, so any of them would change a
     * manifest with the guard watching the other door. None may exist.
     * Deleting an unreferenced manifest is the garbage collector's job and is
     * not a change to one.
     */
    public function test_nothing_updates_a_manifest_around_its_immutability_guard(): void
    {
        $offenders = [];

        foreach ($this->applicationFiles() as $relative => $code) {
            $raw = preg_match('/\b(?:UPDATE|REPLACE\s+INTO)\s+`?project_version_manifests\b/i', $code) === 1;

            $builder = false;

            foreach ($this->statementsNaming($code, ["table('project_version_manifests')", 'table("project_version_manifests")', 'ProjectVersionManifest::']) as $statement) {
                if (preg_match('/->(?:update|updateOrInsert|upsert|increment|decrement|incrementEach|decrementEach)\s*\(/', $statement) === 1) {
                    $builder = true;
                }
            }

            if ($raw || $builder) {
                $offenders[] = $relative;
            }
        }

        $this->assertSame([], $offenders, 'a manifest is updated where its immutability guard cannot see it');
    }

    /** The control, so a pattern that matched nothing could not pass the test above. */
    public function test_the_manifest_scan_finds_a_planted_update(): void
    {
        $planted = "<?php\nDB::table('project_version_manifests')\n    ->where('id', \$id)\n    ->update(['mounts_json' => '[]']);\n";

        $statements = $this->statementsNaming($planted, ["table('project_version_manifests')"]);

        $this->assertCount(1, $statements);
        $this->assertMatchesRegularExpression('/->update\s*\(/', $statements[0]);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Every PHP file under `app/`, comments removed: a table named in a
     * comment is not a read.
     *
     * @return array<string, string> relative path => code
     */
    private function applicationFiles(): array
    {
        $files = [];

        foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
            $code = '';

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (! is_array($token)) {
                    $code .= $token;
                } elseif (! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $code .= $token[1];
                }
            }

            $files['app/'.str_replace('\\', '/', $file->getRelativePathname())] = $code;
        }

        ksort($files);

        return $files;
    }

    /**
     * Each statement, up to its semicolon, that contains one of the needles.
     *
     * @param  list<string>  $needles
     * @return list<string>
     */
    private function statementsNaming(string $code, array $needles): array
    {
        $statements = [];

        foreach ($needles as $needle) {
            $offset = 0;

            while (($at = strpos($code, $needle, $offset)) !== false) {
                $end = strpos($code, ';', $at);
                $statements[] = substr($code, $at, $end === false ? null : $end - $at);
                $offset = $at + strlen($needle);
            }
        }

        return $statements;
    }
}
