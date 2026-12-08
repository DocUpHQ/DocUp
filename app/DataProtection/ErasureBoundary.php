<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\DataProtection;

/**
 * 🛑 §8.22.9's erasure boundary, stated once and printed wherever it matters.
 *
 * "The erasure boundary MUST be stated honestly: DocUp erases **platform**
 * personal data and provides tombstones plus a documented rebuild/withdraw
 * procedure for data embedded in documentation **content** or git provenance,
 * which is the operator's controller responsibility. Analytics visitor hashes
 * make reader erasure impossible **by design** — that is the point, and it is
 * why the salt must be destroyed. Backups are 'beyond use' per ICO guidance,
 * with the rotation window as the effective latency."
 *
 * The clause asks for honesty rather than for a feature, and honesty has a
 * failure mode of its own: a statement that lives only in the operator
 * documentation is a statement nobody reads at the moment it matters. So it
 * lives here, as one constant, and `docup:erase` prints it before it does
 * anything, `docup:dsar:export` includes it in the bundle, and `doctor` has it
 * available. One text, four places, no paraphrase.
 *
 * 🛑 Nothing here is a claim of certification. §6.5 is explicit that DocUp
 * makes none, and each statement below is a description of what the software
 * does — not a legal conclusion about what the operator's obligations are.
 */
final class ErasureBoundary
{
    /**
     * What erasure reaches, and what it does not.
     *
     * Written for an operator about to run `docup:erase`, in the order the
     * questions actually get asked.
     *
     * @var list<string>
     */
    public const array STATEMENTS = [
        'DocUp erases PLATFORM personal data: the account, its labels, its sessions, its notification '
            .'preferences and the traces of its use. What it erases is declared, per column, in '
            .'App\DataProtection\PersonalDataRegister, and a column classified as personal data with no entry '
            .'there fails CI.',

        'The audit log is NOT erased, and the chain still verifies afterwards. It hashes opaque identifiers '
            .'only (§8.22.5) — an actor id, a subject reference, a reason code — so the record of what was '
            .'done survives while the name of who did it does not. Display labels live in actor_labels, which '
            .'erasure overwrites with a tombstone.',

        'Personal data embedded in DOCUMENTATION CONTENT or in git provenance is NOT erased, and is not '
            .'DocUp\'s to erase. A name in a committed CHANGELOG, an email in a git author line, a '
            .'screenshot in a published page: DocUp holds these as content it was given. Removing them means '
            .'changing the source and rebuilding — the procedure is in the operator documentation, and it is '
            .'the operator\'s responsibility as controller (§8.22.9).',

        'Reader analytics are NOT erasable, by design. Page views and search queries carry a visitor hash '
            .'computed with a salt that is destroyed every 24 hours (§8.17.3), so there is no key left to '
            .'find a person\'s rows by. That is the point of the design rather than a limitation of it, and '
            .'it is why the salt must be destroyed rather than kept "in case".',

        'Backups are not rewritten. They are "beyond use" in the ICO\'s sense — not searched, not restored '
            .'selectively, and overwritten by rotation. The backup rotation window is therefore the '
            .'effective erasure latency for data already captured (§15.3).',

        'Soft-deleted rows are hard-purged 30 days after deletion by a scheduled job the operator cannot '
            .'disable (§8.22.6). Thirty days is the erasure latency floor for anything deleted through the '
            .'dashboard rather than erased through this command.',
    ];

    /**
     * 🛑 The content and git-provenance procedure, printed when erasure runs.
     *
     * §8.22.9 asks for "tombstones plus a documented rebuild/withdraw
     * procedure". The tombstone is `erasure_requests`; this is the procedure,
     * and it is numbered because an operator following it under time pressure
     * needs steps rather than prose.
     *
     * @var list<string>
     */
    public const array CONTENT_PROCEDURE = [
        'Identify the versions whose published content carries the data. `docup:search` across the '
            .'installation finds occurrences in indexed text; a name in an image or a PDF will not be found '
            .'this way and needs the source repository searched directly.',

        'Change the SOURCE. DocUp builds what the repository contains, so editing a published artifact '
            .'would be undone by the next build — and §4.3 forbids anything on the serving path rewriting '
            .'documentation, so there is deliberately no way to edit it in place.',

        'For git provenance — an author name or address in commit metadata — rewriting history is the only '
            .'removal, and it is a repository decision with consequences DocUp cannot see. Where history is '
            .'not rewritten, record that: the data remains, and the erasure record should say so.',

        'Rebuild the affected versions (`docup:build`), confirm the content is gone from the published '
            .'output, then purge any retained build artifacts that still carry it. §20.3 keeps 3 artifact '
            .'copies by default, so the previous build is still on disk until it rolls off.',

        'Record what was done against this erasure\'s tombstone. An erasure whose content half was never '
            .'completed should not read as complete, and `erasure_requests.operator_actions` is where that '
            .'is visible.',
    ];
}
