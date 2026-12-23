<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Access\AccessSurface;
use App\Access\PolicySimulator;
use App\Access\SimulatedIdentity;
use App\Access\SimulationRefused;
use App\Api\Presenter;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Mcp\AgentSimulation;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * §8.12.25's policy simulator, through a token.
 *
 * 🛑 This endpoint exists because §8.19.1's parity clause said it had to:
 * "every capability reachable in the dashboard MUST be reachable through the
 * API, asserted by a test that fails when a dashboard mutation has no API
 * equivalent". `DashboardParityTest` was that test, and
 * `project.policy.simulate` was the one capability it named — an operator could
 * answer "would this reader reach this page" by clicking, and a script could
 * not. Automation that has to drive a browser is automation nobody writes, so
 * the asymmetry meant §8.12.22's nightly reachability checking had no
 * first-party way to run.
 *
 * 🛑 A `POST` for a question that changes nothing, deliberately: the identity
 * being simulated is a subject identifier, and §9.3/§14 keep subject
 * identifiers out of query strings and therefore out of access logs and
 * `Referer` headers. §8.22.5's audit row records the simulation either way, so
 * the request is not idempotent in the sense that matters — it leaves a trace.
 *
 * 🛑 `host` is required here and nullable on the dashboard's page, and the
 * difference is not an oversight: the page must render before anything has
 * been asked, and an API that answered 200 with an empty body for a missing
 * parameter would be an API whose clients cannot tell "no answer" from "denied".
 */
final class PolicySimulationController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  PolicySimulator  $simulator  the policy simulator (§8.12.25)
     * @param  AgentSimulation  $agents  its agent view (§8.24.7)
     */
    public function __construct(
        private readonly PolicySimulator $simulator,
        private readonly AgentSimulation $agents,
    ) {}

    /**
     * Simulate one access decision (§8.12.25).
     *
     * @throws ValidationException on an unusable request
     * @throws HttpException 404 for a
     *                       project this token cannot reach
     */
    public function __invoke(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'host' => ['required', 'string', 'max:253'],
            'path' => ['sometimes', 'string', 'max:2048'],
            'identity' => ['sometimes', 'string', 'in:anonymous,reader,member'],
            'subject' => ['sometimes', 'nullable', 'string', 'uuid'],
            'address' => ['sometimes', 'nullable', 'ip'],
            'surface' => ['sometimes', 'string', 'in:proxy,download,search,addons'],
        ]);

        $path = is_string($validated['path'] ?? null) && $validated['path'] !== ''
            ? $validated['path']
            : '/';

        try {
            $answer = $this->simulator->simulate(
                about: $resolved,
                identity: $this->identity($validated),
                host: (string) $validated['host'],
                path: $path,
                surface: AccessSurface::tryFrom(
                    is_string($validated['surface'] ?? null) ? $validated['surface'] : 'proxy',
                ) ?? AccessSurface::Proxy,
            );
        } catch (SimulationRefused $refused) {
            /*
             * 🛑 422 with the service's own reason code, not a 404 and not a
             * 500. §8.19.1's refusal contract is a stable identifier a client
             * may branch on, and "the identity you named is deprovisioned" is
             * a different answer from "that project does not exist" — reading
             * one as the other is how an operator concludes a policy is broken
             * when a reader row is simply gone.
             */
            return new JsonResponse(
                ['error' => $refused->reasonCode, 'message' => $refused->getMessage()],
                422,
            );
        }

        Audit::record(
            action: 'policy.simulated',
            actorType: ActorType::ApiToken,
            organisationId: $resolved->organisation_id,
            actorId: $this->actingToken($request)->id,
            subjectType: 'project',
            subjectId: $resolved->id,
            reasonCode: $answer->decision?->reason->value,
            ruleId: $answer->decision?->rule?->id,
            payload: [
                /*
                 * 🛑 §8.22.5: identifiers, codes and references only. The same
                 * payload the dashboard's simulator records, because the same
                 * question asked by two credentials must be one audit trail —
                 * an operator reading "who simulated what" should not have to
                 * know which surface was used.
                 */
                'summary' => $answer->summary(),
                'identity_kind' => $answer->identity->kind->value,
                'surface' => $validated['surface'] ?? 'proxy',
            ],
        );

        return new JsonResponse(['data' => Presenter::policySimulation($answer, $this->agents->view($answer))]);
    }

    /**
     * The identity to simulate.
     *
     * 🛑 Anonymous unless a subject is named, which is the fail-closed reading:
     * a typo in `identity` must not silently simulate a member.
     *
     * @param  array<string, mixed>  $validated
     */
    private function identity(array $validated): SimulatedIdentity
    {
        $address = is_string($validated['address'] ?? null) ? $validated['address'] : null;
        $subject = is_string($validated['subject'] ?? null)
            ? Uuid::tryToBytes($validated['subject'])
            : null;

        if ($subject === null) {
            return SimulatedIdentity::anonymous($address);
        }

        return match ($validated['identity'] ?? 'anonymous') {
            'reader' => SimulatedIdentity::reader($subject, $address),
            'member' => SimulatedIdentity::member($subject, $address),
            default => SimulatedIdentity::anonymous($address),
        };
    }
}
