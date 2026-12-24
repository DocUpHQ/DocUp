<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Install;

use App\Auth\Capability;
use App\Auth\InstallationOwners;
use App\Auth\OrganisationContext;
use App\Auth\PasswordPolicy;
use App\Auth\Role;
use App\Auth\Scope;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Organisations\Organisations;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * 🛑 Somebody has to be able to create the first organisation.
 *
 * §12 gives `installation.organisation.create` to `installation_owner` alone,
 * and §8.13.6 forbids any bearer token from holding an installation-scope
 * administrative capability — so the first organisation can only be created by
 * a signed-in installation owner. §17's Phase 33 exit criterion rests on that,
 * because its one non-token step is exactly this.
 *
 * Nothing in `app/` once wrote the role: `docup:install` created a `users` row
 * and stopped, so a correctly installed DocUp could not create its first
 * organisation through the dashboard, the API or anything else, while
 * `docup:doctor` reported it healthy.
 *
 * 🛑 It was invisible because every test that needed the role **inserted it
 * directly**, this file's own fixtures included until it was written. That is
 * the phase's recurring shape stated as plainly as it gets: a control
 * exercised only where the test also stages it is a control nothing checks.
 * So the first test here drives `docup:install` rather than the service.
 */
final class InstallationOwnerTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->forget();
    }

    // ------------------------------------------------------- the installer

    /**
     * 🛑 Drives the command, not the service.
     *
     * A test that called `InstallationOwners::grant()` would have passed
     * against the broken installer, because the broken installer's defect was
     * that it never called anything. The only test that could have caught it
     * is one that runs what an operator runs.
     */
    public function test_the_installer_grants_the_role_to_the_account_it_creates(): void
    {
        DB::table('role_assignments')->delete();
        DB::table('users')->delete();

        /*
         * 🛑 §8.1.8's administrator step is interactive by design — the
         * password "is read interactively and never accepted as an argument,
         * because an argument lands in the shell history and in the process
         * list" — and the guard is `$this->input->isInteractive()`, which
         * Symfony sets false whenever stdin is not a terminal. A test runner
         * never has one, so without this the step skips and a test asserting
         * on what it did passes vacuously. This test's first draft did.
         *
         * `SHELL_INTERACTIVE` is Symfony's own escape hatch for exactly this,
         * and it is restored afterwards so one test cannot change how the next
         * one is driven.
         */
        $wasInteractive = getenv('SHELL_INTERACTIVE');
        putenv('SHELL_INTERACTIVE=1');

        try {
            $this->driveTheInstaller();
        } finally {
            putenv(is_string($wasInteractive)
                ? 'SHELL_INTERACTIVE='.$wasInteractive
                : 'SHELL_INTERACTIVE');
        }

        $user = User::query()->where('email', 'ada@example.test')->first();

        $this->assertInstanceOf(User::class, $user);

        $this->assertDatabaseHas('role_assignments', [
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => Scope::Installation->value,
            'role' => Role::InstallationOwner->value,
            /*
             * §8.13.7's reconciliation strips only the rows it owns. A grant
             * marked `scim` or `oidc` would be removed the first time a
             * directory sync found no matching group, taking the
             * installation's only owner with it.
             */
            'source' => 'manual',
        ]);

        $this->assertTrue(
            $user->can(Capability::InstallationOrganisationCreate->value),
            'the account the installer creates must be able to create the first organisation',
        );

        /*
         * 🛑 §8.13.2: "On a fresh single-operator install the owner holds
         * both" (RM-131). An installer that granted the owner role alone
         * would leave identity-provider configuration and the audit export
         * with no holder on any installation.
         */
        $this->assertDatabaseHas('role_assignments', [
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => Scope::Installation->value,
            'role' => Role::InstallationSecurityAdmin->value,
            'source' => 'manual',
        ]);
        $this->assertTrue($user->can(Capability::InstallationAuditExport->value));
    }

    /**
     * Run `docup:install` as an operator does, answering its prompts.
     *
     * 🛑 `$this->artisan()` here and not `Artisan::call()`, because the
     * prompt answers are the point and only the fluent helper supplies them.
     * The `PendingCommand` annotation is the convention
     * `Tests\Feature\Analytics\RetentionTest` documents for the
     * `PendingCommand|int` union Larastan refuses a method call on.
     */
    /**
     * 🛑 RM-202 (P33's owed obligation): a provisioning script with no
     * terminal names the first administrator with flags and hands the
     * password over in a file. The account gets both of its roles and the
     * password, and the password is never an argument.
     */
    public function test_the_installer_creates_the_first_administrator_without_a_terminal(): void
    {
        DB::table('role_assignments')->delete();
        DB::table('users')->delete();

        $file = tempnam(sys_get_temp_dir(), 'docup-admin-');
        file_put_contents($file, "Ferrous-lantern-antiquary-7\n");

        try {
            /** @var PendingCommand $command */
            $command = $this->artisan('docup:install', [
                '--skip-migrations' => true,
                '--no-interaction' => true,
                '--admin-name' => 'Grace Hopper',
                '--admin-email' => 'grace@example.test',
                '--admin-password-file' => $file,
            ]);
            $command->assertExitCode(0)->run();
        } finally {
            @unlink($file);
        }

        $user = User::query()->where('email', 'grace@example.test')->sole();

        $this->assertSame('Grace Hopper', $user->name);
        $this->assertTrue(Hash::check('Ferrous-lantern-antiquary-7', (string) $user->password), 'the trailing newline became part of the password');
        $this->assertTrue($user->can(Capability::InstallationOrganisationCreate->value), 'the first administrator cannot create the first organisation');
        $this->assertDatabaseHas('role_assignments', ['subject_id' => $user->id, 'role' => Role::InstallationOwner->value]);
        $this->assertDatabaseHas('role_assignments', ['subject_id' => $user->id, 'role' => Role::InstallationSecurityAdmin->value]);
    }

    /**
     * 🛑 The first install from a checkout, whose `.env` has no audit key yet,
     * still creates the owner. The key was written to `.env` and not loaded,
     * so granting the owner's roles threw AuditKeyMissing and the account was
     * rolled back (RM-801, B25-4).
     */
    public function test_a_first_install_that_writes_the_audit_key_still_creates_the_owner(): void
    {
        DB::table('role_assignments')->delete();
        DB::table('users')->delete();

        $checkout = $this->app->basePath();
        $scratch = sys_get_temp_dir().'/docup-install-'.bin2hex(random_bytes(6));
        mkdir($scratch);
        file_put_contents($scratch.'/.env', "APP_NAME=DocUp\nDOCUP_AUDIT_KEY=\n");
        $file = tempnam(sys_get_temp_dir(), 'docup-admin-');
        file_put_contents($file, "Ferrous-lantern-antiquary-7\n");

        config()->set('docup.audit.key', '');
        $this->app->setBasePath($scratch);

        try {
            /** @var PendingCommand $command */
            $command = $this->artisan('docup:install', [
                '--skip-migrations' => true,
                '--no-interaction' => true,
                '--admin-name' => 'Grace Hopper',
                '--admin-email' => 'grace@example.test',
                '--admin-password-file' => $file,
            ]);
            $command->assertExitCode(0)->run();

            $this->assertMatchesRegularExpression('/^DOCUP_AUDIT_KEY=[0-9a-f]{64}$/m', (string) file_get_contents($scratch.'/.env'));
        } finally {
            $this->app->setBasePath($checkout);
            @unlink($file);
            @unlink($scratch.'/.env');
            @rmdir($scratch);
        }

        $user = User::query()->where('email', 'grace@example.test')->sole();

        $this->assertDatabaseHas('role_assignments', ['subject_id' => $user->id, 'role' => Role::InstallationOwner->value]);
        $this->assertDatabaseHas('role_assignments', ['subject_id' => $user->id, 'role' => Role::InstallationSecurityAdmin->value]);
    }

    /**
     * The flag path is held to the same password policy as the prompt, and
     * an incomplete set of flags creates nothing rather than half an account.
     *
     * @param  array<string, string>  $flags
     */
    #[DataProvider('incompleteAdministrators')]
    public function test_an_unusable_non_interactive_administrator_creates_nothing(array $flags, ?string $password): void
    {
        DB::table('role_assignments')->delete();
        DB::table('users')->delete();

        $file = null;

        if ($password !== null) {
            $file = tempnam(sys_get_temp_dir(), 'docup-admin-');
            file_put_contents($file, $password);
            $flags['--admin-password-file'] = $file;
        }

        try {
            // 🛑 RM-635 (§8.1.8): and the command fails, so a provisioning script stops.
            /** @var PendingCommand $command */
            $command = $this->artisan('docup:install', ['--skip-migrations' => true, '--no-interaction' => true, ...$flags]);
            $command->assertFailed();
            $command->run();
        } finally {
            if ($file !== null) {
                @unlink($file);
            }
        }

        $this->assertSame(0, User::query()->count());
    }

    /** @return array<string, array{array<string, string>, string|null}> */
    public static function incompleteAdministrators(): array
    {
        $named = ['--admin-name' => 'Grace Hopper', '--admin-email' => 'grace@example.test'];

        return [
            'a password under the policy' => [$named, 'short'],
            'no password file' => [$named, null],
            'a missing password file' => [[...$named, '--admin-password-file' => '/nonexistent/docup-admin'], null],
            'no name' => [['--admin-email' => 'grace@example.test'], 'Ferrous-lantern-antiquary-7'],
            'not an e-mail address' => [['--admin-name' => 'Grace Hopper', '--admin-email' => 'grace'], 'Ferrous-lantern-antiquary-7'],
        ];
    }

    private function driveTheInstaller(): void
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:install', ['--skip-migrations' => true]);

        $command
            ->expectsConfirmation('Create the first administrator account now?', 'yes')
            ->expectsQuestion('Name', 'Ada Lovelace')
            ->expectsQuestion('Email address', 'ada@example.test')
            /*
             * 🛑 The prompt names the floor, so this string is built from
             * `PasswordPolicy::MINIMUM_LENGTH` rather than typed out. A literal
             * here would have to be edited in step with the policy, and the
             * failure mode when somebody forgot is this test going red for a
             * reason that has nothing to do with what it asserts - which is
             * exactly what happened when the floor moved from 12 to 15.
             */
            ->expectsQuestion(
                sprintf(
                    'Password (at least %d characters, with upper and lower case, a number and a symbol; not echoed, not stored in shell history)',
                    PasswordPolicy::MINIMUM_LENGTH,
                ),
                // Long enough, with all four character types the policy asks for.
                'Ferrous-lantern-antiquary-7',
            )
            ->assertSuccessful();
    }

    public function test_a_second_run_does_not_grant_the_role_twice(): void
    {
        $user = $this->administrator();

        $owners = app(InstallationOwners::class);

        $first = $owners->grant($user, 'docup:install');
        $second = $owners->grant($user, 'docup:install');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $owners->count());
    }

    // --------------------------------------------- what the role unlocks

    public function test_the_owner_creates_the_first_organisation_and_a_bare_account_cannot(): void
    {
        $outsider = $this->administrator('outsider@example.test');

        $this->actingAs($outsider)
            ->postJson('/api/v3/organisations', ['slug' => 'nope', 'name' => 'Nope'])
            ->assertForbidden();

        $owner = $this->administrator('owner@example.test');
        app(InstallationOwners::class)->grant($owner, 'test');

        $this->actingAs($owner)
            ->postJson('/api/v3/organisations', [
                'slug' => 'first'.bin2hex(random_bytes(3)),
                'name' => 'First Org',
            ])
            ->assertCreated();
    }

    // -------------------------------------------------------- the doctor

    public function test_the_doctor_fails_when_nobody_owns_the_installation(): void
    {
        DB::table('role_assignments')->delete();

        $this->assertSame('fail', $this->doctorRow()['status']);
    }

    public function test_the_doctor_passes_once_an_owner_exists(): void
    {
        DB::table('role_assignments')->delete();

        app(InstallationOwners::class)->grant($this->administrator(), 'test');

        $row = $this->doctorRow();

        $this->assertSame('pass', $row['status']);
        $this->assertStringContainsString('one installation owner', $row['detail']);
    }

    public function test_an_organisation_scoped_admin_is_not_an_installation_owner(): void
    {
        DB::table('role_assignments')->delete();

        $user = $this->administrator();

        $assignment = new RoleAssignment;

        /*
         * A real organisation, because `role_assignments_scope_id_pairing`
         * refuses an organisation-scoped row with no scope — §10.1 pairs the
         * two in the schema rather than trusting the writer, which is why this
         * test could not fake it.
         */
        $organisation = app(Organisations::class)->create(
            slug: 'scoped'.bin2hex(random_bytes(3)),
            name: 'Scoped Co',
        );

        $assignment->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => Scope::Organisation->value,
            'scope_id' => $organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
        ])->save();

        /*
         * 🛑 The scope is half the answer. An `org_admin` row with the scope
         * read loosely would make every organisation administrator an
         * installation owner, which is §8.12.4's narrowing inverted.
         */
        $this->assertSame(0, app(InstallationOwners::class)->count());
        $this->assertFalse($user->can(Capability::InstallationOrganisationCreate->value));
    }

    // ------------------------------------------------------------ fixtures

    private function administrator(string $email = 'admin@example.test'): User
    {
        return User::query()->create([
            'name' => 'Administrator',
            'email' => $email,
            /*
             * Plain, and the `hashed` cast hashes it with the configured
             * driver. §8.12.16 makes that driver `argon2id`, so a `bcrypt()`
             * string here would throw on the way in — which is the defect this
             * file found in `docup:install` itself.
             */
            'password' => 'x',
        ]);
    }

    /**
     * The doctor's installation-owner row.
     *
     * 🛑 `Artisan::call()` with a buffered output rather than
     * `$this->artisan()`, because the latter is typed `PendingCommand|int` and
     * Larastan refuses a method call on the union — the convention
     * `Tests\Feature\Access\PolicyLinterTest` documents.
     *
     * @return array{status: string, check: string, detail: string, ref: string}
     */
    private function doctorRow(): array
    {
        $output = new BufferedOutput;

        Artisan::call('docup:doctor', ['--json' => true], $output);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $rows */
        $rows = json_decode(trim($output->fetch()), true, 512, JSON_THROW_ON_ERROR);

        foreach ($rows as $row) {
            if ($row['check'] === 'Installation owner') {
                return $row;
            }
        }

        $this->fail('docup:doctor reported no installation-owner row at all');
    }
}
