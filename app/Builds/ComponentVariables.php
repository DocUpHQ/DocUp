<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Credentials\EnvelopeCipher;
use App\Models\Component;
use App\Models\ComponentVariable;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.5.25's component-scoped build environment variables, as a write path.
 *
 * > "🛑 The system MUST support **component-scoped build environment
 * > variables** […] They are scoped to the **component**, not the project, so
 * > that §8.7.10's project-agnostic rule and §8.7.9's content key both stand
 * > unchanged."
 *
 * 🛑 **A secret value leaves this class only into the envelope.** It is sealed
 * with {@see EnvelopeCipher::variableAad()} and never read back here: there is
 * no `reveal`, no `show`, no "verify what I typed" helper, because the one
 * caller that needs the plaintext is {@see ComponentEnvironment} on the build
 * path and every other reader is a way for a secret to reach a response body.
 * §8.5.25 says "never returned by any API or UI" and the only reliable
 * implementation of never is an absent method.
 *
 * 🛑 **The AAD binds the row id, the organisation, the component and the
 * name**, so a sealed value cannot be moved between variables, between
 * components or between tenants by editing a foreign key — and a rename has to
 * re-seal, which {@see self::set()} does by writing a new row rather than
 * updating the name in place. A rename that kept the ciphertext would produce a
 * row whose own build path cannot open it, which fails at build time with a
 * message about authentication rather than about the rename.
 */
final class ComponentVariables
{
    /**
     * 🛑 Names the sandbox and the runner own (§8.5.12, §8.5.8).
     *
     * `DOCUP_` is reserved wholesale: §8.5.12's egress proxy reaches the
     * toolchains as `DOCUP_PROXY_IP` and `DOCUP_PROXY_PORT`, and a component
     * variable able to overwrite either would be a component variable able to
     * route a build's traffic somewhere of its own choosing. The rest are the
     * loader and the shell, where an override is arbitrary code execution
     * inside the sandbox rather than configuration of it.
     *
     * @var list<string>
     */
    public const RESERVED = [
        'PATH',
        'HOME',
        'LD_PRELOAD',
        'LD_LIBRARY_PATH',
        'IFS',
        'BASH_ENV',
        'ENV',
        'SHELL',
        'PYTHONPATH',
        'PYTHONSTARTUP',
        'NODE_OPTIONS',
    ];

    /** The reserved prefix, checked separately because it covers names not yet invented. */
    public const RESERVED_PREFIX = 'DOCUP_';

    /** @param  EnvelopeCipher  $cipher  seals each secret value at rest */
    public function __construct(private readonly EnvelopeCipher $cipher) {}

    /**
     * Set a variable, creating or replacing it.
     *
     * One method rather than `create` and `update`, because the resource is
     * identified by `(component, name)` and a caller configuring a component
     * from a script does not know or care which it is doing — the same reason
     * §8.19.1's floor lists this as a resource rather than as two.
     *
     * @param  string|null  $value  null keeps the stored value, which is only
     *                              permitted when the visibility is unchanged
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws VariableRefused
     */
    public function set(
        Component $component,
        string $name,
        ?string $value,
        bool $isPublic,
        ?string $actorId = null,
    ): ComponentVariable {
        $this->assertNameUsable($name);

        $existing = ComponentVariable::query()
            ->where('component_id', $component->id)
            ->where('name', $name)
            ->first();

        if ($value === null) {
            if (! $existing instanceof ComponentVariable || $existing->is_public !== $isPublic) {
                throw VariableRefused::of(VariableRejection::VisibilityChangeNeedsValue, $name);
            }

            return $existing;
        }

        $this->assertWithinBudget($component, $name, $value, $existing);

        return DB::transaction(function () use ($component, $name, $value, $isPublic, $existing, $actorId): ComponentVariable {
            /*
             * 🛑 The id is generated before the seal, because it is part of the
             * AAD. Letting the database assign it would mean sealing against an
             * id the row does not have yet.
             */
            $id = $existing instanceof ComponentVariable ? $existing->id : Uuid::v7();

            $attributes = [
                'id' => $id,
                'organisation_id' => $component->organisation_id,
                'component_id' => $component->id,
                'name' => $name,
                'is_public' => $isPublic,
                'public_value' => null,
                'envelope_version' => null,
                'kek_fingerprint' => null,
                'wrapped_key' => null,
                'ciphertext' => null,
            ];

            if ($isPublic) {
                $attributes['public_value'] = $value;
            } else {
                $sealed = $this->cipher->seal(
                    ['value' => $value],
                    EnvelopeCipher::variableAad($id, $component->organisation_id, $component->id, $name),
                );

                $attributes['envelope_version'] = $sealed->version;
                $attributes['kek_fingerprint'] = $sealed->kekFingerprint;
                $attributes['wrapped_key'] = $sealed->wrappedKey;
                $attributes['ciphertext'] = $sealed->ciphertext;
            }

            $variable = $existing ?? new ComponentVariable;
            $variable->forceFill($attributes)->save();

            /*
             * 🛑 The name and the visibility, never the value or its length.
             * §8.22.5 keeps the audit chain to identifiers, and a length is a
             * fact about a secret that an attacker with the audit log would
             * rather have than not.
             */
            Audit::record(
                action: $existing instanceof ComponentVariable ? 'component.variable_updated' : 'component.variable_set',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $component->organisation_id,
                actorId: $actorId,
                subjectType: 'component',
                subjectId: $component->id,
                payload: ['name' => $name, 'public' => $isPublic],
            );

            return $variable;
        });
    }

    /**
     * Delete a variable.
     *
     * 🛑 Nothing is rebuilt. A secret variable makes its fragment
     * non-cacheable (§8.5.19), so removing one does not invalidate a cached
     * fragment that was built with it — there is none. A public one is NOT
     * in the build's content key (§8.7.9), so a Build now at the same commit
     * answers `unchanged` and the old value stays until the next commit.
     * RM-825 puts public values in the key; until then, this is why a changed
     * variable seems to do nothing (RM-791, B13-21).
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     */
    public function forget(ComponentVariable $variable, ?string $actorId = null): void
    {
        DB::transaction(function () use ($variable, $actorId): void {
            $variable->delete();

            Audit::record(
                action: 'component.variable_deleted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $variable->organisation_id,
                actorId: $actorId,
                subjectType: 'component',
                subjectId: $variable->component_id,
                payload: ['name' => $variable->name, 'public' => $variable->is_public],
            );
        });
    }

    /** @throws VariableRefused */
    private function assertNameUsable(string $name): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/', $name) !== 1) {
            throw VariableRefused::of(VariableRejection::NameUnusable, $name);
        }

        $upper = strtoupper($name);

        if (str_starts_with($upper, self::RESERVED_PREFIX) || in_array($upper, self::RESERVED, true)) {
            throw VariableRefused::of(VariableRejection::NameReserved, $name);
        }
    }

    /**
     * 🛑 §8.5.25's caps, read in one place.
     *
     * The endpoint publishes these numbers and `assertWithinBudget()`
     * enforces them. Reading the same configuration key in both places is
     * the shape that has failed repeatedly in this phase: the published
     * number and the enforced number drift, and a client is then refused
     * for exceeding a limit the API told it it was within.
     *
     * @return array{max_value_bytes: positive-int, max_component_bytes: positive-int, max_per_component: positive-int}
     */
    public static function limits(): array
    {
        return [
            // Every fallback is the shipped policy rather than a neutral
            // value, for `BuildConfig`'s reason: a mistyped configuration
            // file must not silently remove a cap.
            'max_value_bytes' => BuildConfig::positiveInt('variables.max_value_bytes', 4096),
            'max_component_bytes' => BuildConfig::positiveInt('variables.max_component_bytes', 65536),
            'max_per_component' => BuildConfig::positiveInt('variables.max_per_component', 100),
        ];
    }

    /**
     * 🛑 §8.5.25's two caps, and the count.
     *
     * The budget is computed over the component's **other** variables plus
     * this one, so replacing a large value with a small one is never refused
     * for the space the old one took.
     *
     * @throws VariableRefused
     */
    private function assertWithinBudget(
        Component $component,
        string $name,
        string $value,
        ?ComponentVariable $existing,
    ): void {
        $limits = self::limits();
        $maxValue = $limits['max_value_bytes'];
        $maxTotal = $limits['max_component_bytes'];
        $maxCount = $limits['max_per_component'];

        if (strlen($value) > $maxValue) {
            throw VariableRefused::of(VariableRejection::ValueTooLarge, (string) $maxValue);
        }

        // Refused when it is set, not when a build reads it (RM-568).
        if (strpbrk($value, "\0\r\n") !== false) {
            throw VariableRefused::of(VariableRejection::ValueHasLineBreak);
        }

        /** @var list<ComponentVariable> $others */
        $others = array_values(
            ComponentVariable::query()
                ->where('component_id', $component->id)
                ->where('name', '!=', $name)
                ->get()
                ->all(),
        );

        if ($existing === null && count($others) + 1 > $maxCount) {
            throw VariableRefused::of(VariableRejection::TooMany, (string) $maxCount);
        }

        $total = strlen($name) + strlen($value);

        foreach ($others as $other) {
            /*
             * The stored size, which for a secret is the ciphertext rather
             * than the plaintext it was sealed from. Deliberately: the budget
             * exists to bound what the environment block carries, and the
             * ciphertext is the only size this class can know without opening
             * an envelope it has no reason to open. It over-counts, which is
             * the right direction for a cap.
             */
            $total += strlen($other->name) + strlen((string) ($other->is_public ? $other->public_value : $other->ciphertext));
        }

        if ($total > $maxTotal) {
            throw VariableRefused::of(VariableRejection::ComponentBudgetExceeded, (string) $maxTotal);
        }
    }
}
