<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * Where a Read the Docs import reads its source from.
 *
 * 🛑 **Two implementations, and the second one is not a test double.**
 * {@see RtdApiSource} fetches live through `HardenedEgressClient`;
 * {@see RtdArchiveSource} reads a directory of captured JSON. The capture is a
 * product feature rather than a fixture mechanism, for three reasons that all
 * point the same way:
 *
 *  - A migration is run **once**, against someone else's API, under a
 *    deadline. `--capture` lets the operator save the answers once, read
 *    what they are about to import, dry-run it as often as they like, and
 *    import without the network — rather than discovering on attempt four that
 *    they have spent their rate limit.
 *  - Read the Docs limits authenticated requests to 60 a minute. A project
 *    with subprojects and translations is dozens of requests; re-running the
 *    whole walk to retry one failed step is how an operator gets throttled
 *    halfway through.
 *  - It makes Phase 34's exit criterion — "importing a **real** Read the Docs
 *    project reproduces its version list, its `stable`/`latest` pointers, its
 *    redirects and its subproject URLs" — assertable in CI against a real
 *    project's real responses, with no network in the job. The capture
 *    under `tests/Fixtures/rtd-live` is evidence; the hand-written one under
 *    `tests/Fixtures/rtd` is an assumption about somebody else's API, and
 *    was wrong about the redirects (RM-193).
 *
 * Both land in the same value objects, so a field name is spelled once
 * ({@see RtdProject}).
 */
interface RtdSource
{
    /** @throws PortabilityRefused */
    public function project(string $slug): RtdProject;

    /**
     * @return list<RtdVersion>
     *
     * @throws PortabilityRefused
     */
    public function versions(string $slug): array;

    /**
     * 🛑 Null is "Read the Docs will not show them", and is not an empty list.
     * It shows a project's redirects only to a signed-in maintainer, so a read
     * without a token cannot know whether there are any, and every link that
     * depends on one is at stake. The importer reports it.
     *
     * @return list<RtdRedirect>|null
     *
     * @throws PortabilityRefused
     */
    public function redirects(string $slug): ?array;

    /**
     * @return list<RtdSubproject>
     *
     * @throws PortabilityRefused
     */
    public function subprojects(string $slug): array;

    /**
     * Sibling projects that are translations of this one.
     *
     * 🛑 Each is a full project, because at Read the Docs a translation **is**
     * a separate project (§8.6.12 rejects that model). Its versions have to be
     * fetched separately and become versions of the one DocUp project in
     * another language.
     *
     * @return list<RtdProject>
     *
     * @throws PortabilityRefused
     */
    public function translations(string $slug): array;

    /** Where this source read from, for the import report and the audit event. */
    public function describe(): string;
}
