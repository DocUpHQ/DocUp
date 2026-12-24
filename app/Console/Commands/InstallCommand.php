<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Audit\Audit;
use App\Auth\InstallationOwners;
use App\Auth\PasswordPolicy;
use App\Auth\Role;
use App\Auth\Scope;
use App\Auth\SeparationOfDuty;
use App\Console\Doctor\Checks\DashboardDnsCheck;
use App\Console\Doctor\Checks\DnsWildcardCheck;
use App\Console\Doctor\Checks\TlsIssuanceCheck;
use App\Console\Doctor\DoctorReport;
use App\Models\User;
use App\Support\Origins;
use App\Unsafe\UnsafeMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\text;

/**
 * `docup:install` - the first-run wizard (SPEC 8.1.8).
 *
 * SPEC 4.3/8 is the reason this exists: a self-hoster's first ten minutes
 * decide everything, and the failures that lose an evaluator are configuration
 * failures the application could have explained. So this command does the
 * boring setup, and where it cannot it says exactly which variable to set and
 * which section says why - never just an exception.
 *
 * Idempotent by design. Running it twice is a normal thing for an operator to
 * do when the first run stopped half way, and it must not then destroy what the
 * first run achieved.
 */
final class InstallCommand extends Command
{
    protected $signature = 'docup:install
        {--no-interaction-defaults : Accept every default without prompting}
        {--skip-migrations : Do not run migrations}
        {--admin-name= : Without a terminal: the first administrator\'s name}
        {--admin-email= : Without a terminal: the first administrator\'s e-mail}
        {--admin-password-file= : Without a terminal: a file holding the password (/dev/stdin for a pipe)}';

    protected $description = 'Prepare this installation for first use';

    /** Prepare this installation for first use (§8.1.8). */
    public function handle(): int
    {
        $this->line('');
        $this->line('  <options=bold>DocUp install</>');
        $this->line('');

        if (! $this->checkEnvFile()) {
            return self::FAILURE;
        }

        if (! $this->checkAppKey() || ! $this->checkAuditKey()) {
            return self::FAILURE;
        }

        if (! $this->checkOrigins()) {
            return self::FAILURE;
        }

        if (! $this->runMigrations()) {
            return self::FAILURE;
        }

        $this->preflight();

        /*
         * 🛑 A named administrator that could not be created fails the
         * command (RM-635, §8.1.8). It printed FAIL and exited 0, so a
         * provisioning script reported success for an installation nobody
         * could sign in to. Naming none, or one already existing, is fine.
         */
        $administrator = $this->createFirstAdministrator();
        $this->reportNextSteps();

        return $administrator ? self::SUCCESS : self::FAILURE;
    }

    private function checkEnvFile(): bool
    {
        if (file_exists(base_path('.env'))) {
            $this->line('  <fg=green>ok</>    .env present');

            return true;
        }

        /*
         * An image carries its code read-only and holds no `.env` (RM-29):
         * Compose reads the operator's on the host and hands each container
         * the settings it may have. There is no file to look for or to make.
         */
        if (! is_writable(base_path())) {
            $this->line('  <fg=green>ok</>    settings come from the environment');

            return true;
        }

        if (! file_exists(base_path('.env.example'))) {
            $this->line('  <fg=red>FAIL</>  neither .env nor .env.example exists');

            return false;
        }

        copy(base_path('.env.example'), base_path('.env'));
        $this->line('  <fg=yellow>made</>  .env from .env.example');

        return true;
    }

    /**
     * Whether this process could keep a key it made. Only a checkout can: its
     * `.env` is a file beside the code. An image has none, and a key written
     * anywhere else would be gone with the container.
     */
    private function canKeepKeys(): bool
    {
        $path = base_path('.env');

        return is_file($path) && is_writable($path);
    }

    /**
     * Refuse, with the command that makes the key on the host. The command is
     * printed and the key is not, because this process never has it.
     */
    private function keyMissing(string $name, string $command): bool
    {
        $this->line('  <fg=red>FAIL</>  '.$name.' is not set');
        $this->line('        Make one on the host, in the directory that holds compose.yaml, then start again:');
        $this->line('          '.$command);
        $this->line('          docker compose up -d');

        return false;
    }

    private function checkAppKey(): bool
    {
        if (config('app.key') !== null && config('app.key') !== '') {
            $this->line('  <fg=green>ok</>    APP_KEY set');

            return true;
        }

        if (! $this->canKeepKeys()) {
            return $this->keyMissing('APP_KEY', 'sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env');
        }

        $this->callSilently('key:generate', ['--force' => true]);
        $this->line('  <fg=yellow>made</>  APP_KEY generated');

        // 🛑 SPEC 15.2: losing APP_KEY makes every provider secret
        // unrecoverable. Say so now, while the operator is still paying
        // attention, rather than in a runbook they will read after the loss.
        $this->line('        <fg=gray>Back this up. SPEC 15.2: losing APP_KEY makes every stored</>');
        $this->line('        <fg=gray>provider secret unrecoverable, and there is no way around that.</>');

        return true;
    }

    /**
     * 🛑 §8.22.1: generate `k_audit` if the operator has not.
     *
     * Generated rather than left to the operator because the consequence of
     * omitting it is total: every audited action throws, and §8.22.4 puts the
     * audit row in the same transaction as the mutation, so a missing key means
     * an installation that cannot change any state. An operator should not
     * discover that by creating their first project.
     *
     * In a checkout it is written straight to `.env`, and never echoed. Whoever holds this can forge
     * a chain that verifies, so it does not belong in a terminal scrollback, a
     * screenshot or a support ticket.
     */
    private function checkAuditKey(): bool
    {
        if (Audit::hasKey()) {
            $this->line('  <fg=green>ok</>    DOCUP_AUDIT_KEY set');

            return true;
        }

        if (! $this->canKeepKeys()) {
            return $this->keyMissing('DOCUP_AUDIT_KEY', 'sed -i "s/^DOCUP_AUDIT_KEY=.*/DOCUP_AUDIT_KEY=$(openssl rand -hex 32)/" .env');
        }

        $path = base_path('.env');
        $key = bin2hex(random_bytes(32));
        $contents = (string) file_get_contents($path);

        // Replace an empty declaration if .env.example supplied one, otherwise
        // append. Both shapes occur: a fresh copy of .env.example has the key
        // present but blank.
        if (preg_match('/^DOCUP_AUDIT_KEY=.*$/m', $contents) === 1) {
            $contents = (string) preg_replace('/^DOCUP_AUDIT_KEY=.*$/m', 'DOCUP_AUDIT_KEY='.$key, $contents, 1);
        } else {
            $contents = rtrim($contents).'

DOCUP_AUDIT_KEY='.$key.'
';
        }

        file_put_contents($path, $contents);

        /*
         * 🛑 And loaded into this process. Written to `.env` only, the key was
         * not in the configuration the rest of this run reads, so creating
         * the owner's account threw AuditKeyMissing, the transaction rolled
         * back and a first install from a checkout ended with no owner
         * (RM-801, B25-4).
         */
        config(['docup.audit.key' => $key]);

        $this->line('  <fg=yellow>made</>  DOCUP_AUDIT_KEY generated');
        $this->line('        <fg=gray>🛑 SPEC 8.22.1: back this up SEPARATELY from APP_KEY. Whoever holds it</>');
        $this->line('        <fg=gray>can forge an audit chain that verifies. Losing it does not destroy the</>');
        $this->line('        <fg=gray>log, but it ends your ability to prove the log was not altered.</>');

        return true;
    }

    /** 🛑 The invariant that stops the boot, so check it before anything slow. */
    private function checkOrigins(): bool
    {
        try {
            Origins::assert(
                $this->stringConfig('docup.origins.app'),
                $this->stringConfig('docup.origins.docs'),
                $this->stringConfig('docup.origins.preview'),
                UnsafeMode::SingleOrigin->isOn(),
            );
        } catch (\Throwable $e) {
            $this->line('  <fg=red>FAIL</>  origin separation');
            $this->line('        '.wordwrap($e->getMessage(), 92, "\n        "));

            return false;
        }

        if (UnsafeMode::SingleOrigin->isOn()) {
            $this->line('  <fg=yellow>warn</>  DOCUP_UNSAFE_SINGLE_ORIGIN is set: all projects forced public (SPEC 8.1.5)');
        } else {
            $this->line('  <fg=green>ok</>    origin separation (SPEC 8.1.4)');
        }

        if (! Origins::previewsEnabled()) {
            $this->line('  <fg=yellow>warn</>  previews disabled: DOCUP_PREVIEW_APEX unset (a supported configuration)');
        }

        return true;
    }

    /**
     * 🛑 §8.1.8's DNS, wildcard-record and certificate pre-flight.
     *
     * Asked with `doctor`'s own checks rather than a copy of them, so the
     * installer and `doctor` cannot give one installation two answers. After
     * the migrations, because the certificate check reads the ACME account
     * table.
     *
     * Never stops the install. DNS is routinely created after the software,
     * and an installer that refused to finish until it was would be run with
     * this step removed. A failure is printed as a failure, with the record
     * that is missing, and `doctor` asks again.
     */
    private function preflight(): void
    {
        $report = new DoctorReport;

        foreach ([DashboardDnsCheck::class, DnsWildcardCheck::class] as $check) {
            $this->laravel->make($check)->run($report);
        }

        if ($this->developmentOrigins()) {
            /*
             * §8.1.8 asks for a development certificate, and there is none to
             * issue: the edge serves `.localhost` names over HTTP on the
             * loopback (the Caddyfile's HTTPS redirect exempts them by suffix),
             * and a browser treats loopback HTTP as a secure context. Issuing
             * one would mean a CA the application holds. The amendment is
             * recorded against the requirement (RM-37).
             */
            $report->pass('Certificates', 'development origins are served over HTTP on the loopback, so no certificate is needed', 'SPEC 8.1.8');
        } else {
            $this->laravel->make(TlsIssuanceCheck::class)->run($report);
        }

        foreach ($report->results() as $row) {
            $status = match ($row['status']) {
                'pass' => '<fg=green>ok</>  ',
                'fail' => '<fg=red>FAIL</>',
                default => '<fg=yellow>warn</>',
            };

            $this->line('  '.$status.'  '.$row['check'].': '.wordwrap($row['detail'], 80, "\n        "));
        }

        if ($report->hasFailures()) {
            $this->line('        <fg=gray>Installation continues: DNS is often created afterwards. `docup:doctor` asks again.</>');
        }
    }

    /** Whether every configured origin is a `.localhost` name: the development stack. */
    private function developmentOrigins(): bool
    {
        foreach (['app', 'docs', 'preview'] as $key) {
            $origin = $this->stringConfig('docup.origins.'.$key);

            if ($origin !== null && $origin !== 'localhost' && ! str_ends_with($origin, '.localhost')) {
                return false;
            }
        }

        return true;
    }

    private function runMigrations(): bool
    {
        if ($this->option('skip-migrations')) {
            $this->line('  <fg=gray>skip</>  migrations');

            return true;
        }

        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->line('  <fg=red>FAIL</>  database unreachable: '.$e->getMessage());
            $this->line('        <fg=gray>Check DB_HOST, DB_DATABASE, DB_USERNAME and DB_PASSWORD.</>');

            return false;
        }

        /*
         * 🛑 `callSilently` and never `Artisan::call`. Both hide the other
         * command's output, and only this one gives the terminal back. After
         * the facade, every question below is drawn into the hidden output,
         * and the installer waits at an empty line for an answer to something
         * nobody was asked.
         */
        $this->callSilently('migrate', ['--force' => true]);
        $this->line('  <fg=green>ok</>    migrations applied');

        // §10.7: the token registry recorded, which doctor compares themes
        // against. Nothing ran it, so the table stayed empty (RM-801, B25-17).
        $this->callSilently('docup:branding-sync');
        $this->line('  <fg=green>ok</>    theme token definitions recorded');

        return true;
    }

    /**
     * Create the first administrator.
     *
     * The account is the installation's owner and its first security
     * administrator (§12, §8.13.2): the one role that may create the first
     * organisation, and the one that configures identity providers.
     *
     * 🛑 The password is read interactively and never accepted as an argument,
     * because an argument lands in the shell history and in the process list.
     */
    private function createFirstAdministrator(): bool
    {
        if (! class_exists(User::class)) {
            return true;
        }

        if (User::query()->exists()) {
            $this->line('  <fg=green>ok</>    an administrator account already exists');

            return true;
        }

        /*
         * RM-202 (P33's owed obligation): without a terminal, the account
         * comes from flags, and the password from a file or a pipe, never
         * from an argument, for the reason above. Named, or skipped as
         * before: a provisioning script that names no administrator gets
         * none, rather than a prompt it cannot answer.
         */
        $email = $this->option('admin-email');

        if (is_string($email) && $email !== '') {
            return $this->createAdministratorFromOptions($email);
        }

        if ($this->option('no-interaction-defaults') || ! $this->input->isInteractive()) {
            $this->line('  <fg=gray>skip</>  first administrator (non-interactive; name one with --admin-email, --admin-name and --admin-password-file)');

            return true;
        }

        if (! confirm('Create the first administrator account now?', default: true)) {
            return true;
        }

        $name = text('Name', required: true);
        $email = text('Email address', required: true, validate: fn (string $v) => filter_var($v, FILTER_VALIDATE_EMAIL) === false
            ? 'That is not an email address.'
            : null);

        $password = $this->secret(sprintf(
            'Password (at least %d characters, with upper and lower case, a number and a symbol; not echoed, not stored in shell history)',
            PasswordPolicy::MINIMUM_LENGTH,
        ));

        return $this->createAdministrator((string) $name, (string) $email, is_string($password) ? $password : '');
    }

    /**
     * The non-interactive path: name and e-mail from flags, the password
     * read from a file (RM-202).
     *
     * The password's trailing newline is dropped, because `echo` and a
     * here-string add one and nobody means it as part of a password.
     */
    private function createAdministratorFromOptions(string $email): bool
    {
        $name = $this->option('admin-name');
        $file = $this->option('admin-password-file');

        if (! is_string($name) || trim($name) === '') {
            $this->line('  <fg=red>FAIL</>  --admin-email needs --admin-name; no account created');

            return false;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->line('  <fg=red>FAIL</>  --admin-email is not an email address; no account created');

            return false;
        }

        /*
         * `/dev/stdin` by its stream and not by its path. The path opens the
         * pipe a second time, and the pipe `docker compose exec` makes belongs
         * to root, so www-data may read the one it was handed and may not open
         * another (RM-29).
         */
        if ($file === '/dev/stdin') {
            $file = 'php://stdin';
        }

        $readable = is_string($file) && ($file === 'php://stdin' || ($file !== '' && is_readable($file)));
        $password = $readable ? file_get_contents($file) : false;

        if (! is_string($password)) {
            $this->line('  <fg=red>FAIL</>  --admin-email needs a readable --admin-password-file; no account created');

            return false;
        }

        return $this->createAdministrator(trim($name), $email, rtrim($password, "\r\n"));
    }

    /**
     * The account and its two roles, under the password policy, in one
     * transaction. Both paths come here, so neither can be the weaker one.
     */
    private function createAdministrator(string $name, string $email, string $password): bool
    {
        /*
         * 🛑 The SAME policy every later password change uses, not a weaker
         * one of this command's own.
         *
         * This check used to be `strlen($password) < 12`, hardcoded here -
         * so the most privileged account on the installation was created
         * under a weaker rule than any subsequent password change, with no
         * context-word list and no padding check. ASVS 5.0.0 V6.3.4 names
         * exactly this: "if the application includes multiple authentication
         * pathways, there are no undocumented pathways and ... security
         * controls and authentication strength are enforced consistently".
         * An installer is a pathway.
         *
         * Found by the ASVS matrix, which is the sort of thing a question
         * asked from outside finds and a question asked from inside does not.
         */
        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $password],
            ['password' => PasswordPolicy::rules()],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->line('  <fg=red>FAIL</>  '.$error);
            }

            $this->line('  <fg=red>FAIL</>  no account created');

            return false;
        }

        /*
         * 🛑 The account and its role in ONE transaction, and §17's Phase 33
         * exit criterion is why this is not a detail. §12 gives
         * `installation.organisation.create` to `installation_owner` alone, §8.13.6
         * forbids any bearer token from holding it, and nothing else in `app/`
         * writes an `installation_owner` row. A `users` row on its own would be an
         * administrator who could not create the first organisation, through the
         * dashboard or the API, and the product could not be bootstrapped at all.
         *
         * Such a gap is invisible to a test that inserts the role directly: a
         * control correct everywhere it is exercised, and exercised only where it is
         * also staged.
         *
         * One transaction, because a crash between the two leaves exactly the
         * state described above — an account with no role — and the `exists()`
         * guard above would then refuse to try again.
         */
        DB::transaction(function () use ($name, $email, $password): void {
            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                /*
                 * 🛑 `Hash::make()`, which uses the configured driver, and NOT
                 * `bcrypt()`. §8.12.16 sets `hashing.driver` to `argon2id`
                 * with parameters that deliberately override Laravel's weak
                 * m=1024 default, and Eloquent's `hashed` cast calls
                 * `Hash::verifyConfiguration()` on anything that already looks
                 * hashed. A `$2y$` string from `bcrypt()` therefore throws
                 * `Could not verify the hashed value's configuration` — so this
                 * method could not create an administrator at all on a default
                 * installation, which is the first thing a self-hoster does.
                 *
                 * The comment that stood here claimed the Argon2id parameters
                 * while the code called bcrypt. The comment was protecting the
                 * right thing; nothing checked that the code agreed with it.
                 */
                'password' => Hash::make($password),
                'remember_token' => Str::random(60),
            ]);

            app(InstallationOwners::class)->grant($user, 'docup:install');

            /*
             * 🛑 §8.13.2: "On a fresh single-operator install the owner holds
             * both". Without this nobody could configure an installation-scope
             * identity provider or export the audit log from the dashboard,
             * and nothing said so (RM-131). The doctor flags the combination
             * until a second person takes the role.
             */
            app(SeparationOfDuty::class)->grantFirstSecurityAdmin($user, 'docup:install');
        });

        $this->line("  <fg=green>ok</>    administrator created, as this installation's owner and security administrator");
        $this->line('        <fg=gray>Installation owner: the one role that may create the first organisation.</>');
        $this->line('        <fg=gray>Security administrator: identity providers and the audit export. Hand it to a second person</>');
        $this->line('        <fg=gray>with docup:roles:assign, then docup:roles:revoke it from yourself (SPEC 8.13.2).</>');

        return true;
    }

    private function reportNextSteps(): void
    {
        $this->line('');
        $this->line('  <options=bold>Next</>');
        $this->line('    php artisan docup:doctor      check this installation for misconfiguration');
        $this->line('    php artisan docup:classify    confirm every column carries a data classification');
        $this->line('');
        // A trial answers over plain HTTP, on the port Compose publishes (RM-387).
        $port = config('tls.published_http_port');
        $this->line(sprintf(
            '    Dashboard: <fg=cyan>%s</>   Documentation: <fg=cyan>%s</>',
            Origins::dashboardUrl(config('app.url'), config('docup.origins.app'), $port),
            Origins::dashboardUrl(null, config('docup.origins.docs'), $port),
        ));
        $this->line('');
    }

    private function stringConfig(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
