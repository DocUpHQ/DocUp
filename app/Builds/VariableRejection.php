<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

/**
 * Why a component variable write was declined (§8.5.25).
 *
 * The identifiers are part of the public contract once shipped (§8.1.11):
 * §8.19.1's OpenAPI document names them.
 */
enum VariableRejection: string
{
    /**
     * Not a name a POSIX environment can carry.
     *
     * `execve` takes the environment as `NAME=value` strings, so a name with
     * `=` in it is unrepresentable and a name starting with a digit is
     * unreadable by every shell a generator might call. Refused here rather
     * than discovered when a build's `sh -c` reports a syntax error.
     */
    case NameUnusable = 'variable.name_unusable';

    /**
     * 🛑 The name belongs to the runner or to the sandbox.
     *
     * A variable called `DOCUP_PROXY_IP` would override §8.5.12's egress
     * proxy address inside the container — which is the whole build-network
     * isolation boundary, set as an environment variable because that is how
     * the toolchains read it. `PATH` and `LD_PRELOAD` are the same shape of
     * problem one layer down. A component's own variables are configuration,
     * not a way to reconfigure the sandbox they run in.
     */
    case NameReserved = 'variable.name_reserved';

    /** Over `builds.variables.max_value_bytes`. */
    case ValueTooLarge = 'variable.value_too_large';

    /**
     * A NUL, CR or LF in the value (RM-568, §8.5.25). The run specification
     * carries each variable as one line, so a PEM key or a JSON service
     * account was accepted and then failed every build of the component as
     * an unexplained infrastructure error.
     */
    case ValueHasLineBreak = 'variable.value_has_line_break';

    /** The component's variables would exceed `builds.variables.max_component_bytes`. */
    case ComponentBudgetExceeded = 'variable.component_budget_exceeded';

    /** Over `builds.variables.max_per_component`. */
    case TooMany = 'variable.too_many';

    /**
     * 🛑 A visibility flip arrived without a value.
     *
     * Turning a secret into a public variable moves its value from the
     * envelope into `public_value`, which enters §8.5.19's fragment digest
     * and §8.5.21's redaction stops applying to it. Done by flipping one
     * field, that is the system declassifying a secret it was trusted with,
     * on the strength of a request that never mentioned the value — and the
     * reverse direction is just as wrong, because a value that has been in a
     * digest and a log is not made secret by being re-encrypted.
     *
     * So a flip needs the value again. The operator who supplies it has said
     * what they are publishing; the one who did not may not have known the
     * old value was still there.
     */
    case VisibilityChangeNeedsValue = 'variable.visibility_change_needs_value';
}
