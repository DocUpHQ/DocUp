<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Concerns;

use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\EmailAddress;
use App\Support\Uuid;

/**
 * How the operator commands name what they act on (O-01, RM-22).
 *
 * Here rather than beside the commands because every class under
 * `App\Console\Commands` is a final command (the architecture preset), and a
 * trait is neither.
 *
 * The commands are the third of §17 Phase 42's three ways in — dashboard, API,
 * CLI — and they take the names an operator has in front of them: a project
 * as its UUID, as `organisation/project`, or as a bare slug when exactly one
 * project has it; an organisation as its UUID or slug; a person as their
 * e-mail address.
 *
 * 🛑 **A command runs on the host, so it has no organisation until it names
 * one.** Each lookup spans every organisation, and the command then declares
 * the subject's organisation for the rest of its run, so every write it makes
 * is scoped exactly as the same write through the API would be.
 *
 * 🛑 **Secrets are read, never passed.** A value on the command line is in
 * the shell's history and in every process listing on the host; a secret is
 * read from standard input, one line per secret, or prompted for without
 * echo when a person is at the terminal.
 */
trait ResolvesCliSubjects
{
    /**
     * A project by UUID, `organisation/project` or an unambiguous slug; null,
     * with the reason printed, when there is no such project or several.
     */
    protected function resolveProject(OrganisationContext $context, string $reference): ?Project
    {
        $found = $context->acrossAllOrganisations(function () use ($reference): array {
            $id = Uuid::tryToBytes($reference);

            if ($id !== null) {
                return Project::query()->whereKey($id)->get()->all();
            }

            if (str_contains($reference, '/')) {
                [$organisation, $slug] = explode('/', $reference, 2);
                $owner = Organisation::query()->where('slug', $organisation)->first();

                return $owner === null ? [] : Project::query()
                    ->where('organisation_id', $owner->id)
                    ->where('slug', $slug)
                    ->get()
                    ->all();
            }

            return Project::query()->where('slug', $reference)->limit(2)->get()->all();
        });

        if (count($found) > 1) {
            $this->components->error('"'.$reference.'" names a project in more than one organisation; use organisation/project');

            return null;
        }

        $project = $found[0] ?? null;

        if (! $project instanceof Project) {
            $this->components->error('no project "'.$reference.'"');

            return null;
        }

        $context->for($project->organisation_id);

        return $project;
    }

    /** An organisation by UUID or slug, declared for the rest of the run. */
    protected function resolveOrganisation(OrganisationContext $context, string $reference): ?Organisation
    {
        $organisation = $context->acrossAllOrganisations(function () use ($reference): ?Organisation {
            $id = Uuid::tryToBytes($reference);

            return $id !== null
                ? Organisation::query()->whereKey($id)->first()
                : Organisation::query()->where('slug', $reference)->first();
        });

        if (! $organisation instanceof Organisation) {
            $this->components->error('no organisation "'.$reference.'"');

            return null;
        }

        $context->for($organisation->id);

        return $organisation;
    }

    /** A person by e-mail address, case-insensitively, as addresses are stored. */
    protected function resolveUser(string $email): ?User
    {
        $user = User::query()->where('email', mb_strtolower(trim($email)))->first();

        // The collation ignores accents; an address that differs by one is
        // another person's (RM-781, B35-9).
        if ($user instanceof User && ! EmailAddress::same($email, $user->email)) {
            $user = null;
        }

        if (! $user instanceof User) {
            $this->components->error('no account for "'.$email.'"');
        }

        return $user;
    }

    /**
     * The `--as` person's id, for the audit row; null when the option is
     * absent, so the write is recorded as the system's. False when the option
     * names nobody, which the caller treats as a refusal.
     *
     * The value is passed in rather than read here, because not every command
     * that uses this trait has an `--as` option.
     */
    protected function actorId(mixed $email): string|false|null
    {
        if (! is_string($email) || $email === '') {
            return null;
        }

        $user = $this->resolveUser($email);

        return $user instanceof User ? $user->id : false;
    }

    /**
     * One secret: a hidden prompt when the command is interactive, and the
     * next line of standard input under `--no-interaction`, which is how a
     * script pipes it in.
     */
    protected function readSecret(string $name): string
    {
        if ($this->input->isInteractive()) {
            $value = $this->secret($name);

            return is_string($value) ? $value : '';
        }

        $line = fgets(STDIN);

        return $line === false ? '' : rtrim($line, "\r\n");
    }

    /**
     * A whole-number option: null when it was not given, false, with the
     * reason printed, when it was given and is not one.
     *
     * 🛑 Refused, never read as "not given" (RM-640, §8.12.16). `is_numeric()`
     * passed `--max-uses=5x` over as no limit and `--position=first` as last,
     * so a command asked for a protection did its work without it and
     * exited 0.
     */
    protected function wholeNumberOption(string $name, int $minimum = 1): int|false|null
    {
        $value = $this->option($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || ! ctype_digit($value) || (int) $value < $minimum) {
            $this->components->error('--'.$name.' must be a whole number of at least '.$minimum.'; nothing was changed');

            return false;
        }

        return (int) $value;
    }

    /**
     * Strings from a repeatable option, without empties.
     *
     * @return list<string>
     */
    protected function listOption(string $name): array
    {
        $values = $this->option($name);

        return is_array($values)
            ? array_values(array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== ''))
            : [];
    }

    /**
     * Run a binding's change in the binding's own scope (RM-372).
     *
     * An organisation's or a project's binding inside its organisation, as
     * before; an installation's, which belongs to no organisation, across
     * all of them. The lifecycle commands refused an installation binding
     * outright, because there was no organisation to run it in, so LDAP, mTLS
     * and header trust (installation scope only) could not be made active.
     *
     * @template T
     *
     * @param  string|null  $organisationId  raw 16 bytes; null for the installation's
     * @param  \Closure(): T  $work
     * @return T
     */
    protected function inBindingScope(OrganisationContext $context, ?string $organisationId, \Closure $work): mixed
    {
        return $organisationId === null
            ? $context->acrossAllOrganisations($work)
            : $context->withinOrganisation($organisationId, $work);
    }

    /** @param  array<string, mixed>  $payload */
    protected function emitJson(array $payload): void
    {
        $this->line((string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
