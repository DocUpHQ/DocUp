<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * §15.2's backup set, in one place.
 *
 * > "🛑 The backup set is non-obvious and interdependent: MySQL; the artifact
 * > tree or object store; `APP_KEY` **and** `APP_PREVIOUS_KEYS`; the audit HMAC
 * > key `k_audit` (held outside `APP_KEY`); the Ed25519 grant keypair; the
 * > certificate store; envelope data keys."
 *
 * Every member of that sentence is a case here, including the ones that are
 * not files — because the failure §15.2 is warning about is an operator who
 * backed up what they could see. `grant_keypair`, `certificate_store` and
 * `envelope_data_keys` are rows in the dump, sealed by a KEK derived from
 * `APP_KEY` (§9.1.7), so they are listed as `InsideTheDatabase` rather than
 * omitted: a set that mentions only files would be a set that reads as complete
 * while `APP_KEY` sits nowhere.
 *
 * 🛑 `order()` is the restore order and it is not cosmetic. §15.2: "artifacts
 * before the database, because version rows reference build ids." Reverse that
 * and the window between the two restores is a database describing builds whose
 * bytes are not there yet — every one of which resolves, authorises, and then
 * 404s at the edge with nothing logged as wrong.
 */
enum BackupItem: string
{
    case Artifacts = 'artifacts';
    case ThemeAssets = 'theme_assets';
    case Database = 'database';
    case AppKey = 'app_key';
    case PreviousKeys = 'app_previous_keys';
    case AuditKey = 'audit_key';
    case GrantKeypair = 'grant_keypair';
    case CertificateStore = 'certificate_store';
    case EnvelopeDataKeys = 'envelope_data_keys';
    case SearchIndex = 'search_index';
    case FragmentCache = 'fragment_cache';
    case RenderedThemeCss = 'rendered_theme_css';
    case EdgeCertificateStore = 'edge_certificate_store';

    /** How the backup set holds the item. */
    public function kind(): BackupKind
    {
        return match ($this) {
            self::Artifacts, self::ThemeAssets, self::Database => BackupKind::Copied,
            self::AppKey, self::PreviousKeys, self::AuditKey => BackupKind::OperatorHeld,
            self::GrantKeypair, self::CertificateStore, self::EnvelopeDataKeys => BackupKind::InsideTheDatabase,
            self::SearchIndex, self::FragmentCache, self::RenderedThemeCss, self::EdgeCertificateStore => BackupKind::Derivable,
        };
    }

    /**
     * The restore order. 🛑 Artifacts (10) before the database (30).
     *
     * Operator-held material is 0 because it is checked before anything is
     * written: a restore that discovers the wrong `APP_KEY` after the dump has
     * been applied has already replaced the schema it would need to roll back
     * to. Derivable members have no order; they are rebuilt afterwards.
     */
    public function order(): ?int
    {
        return match ($this) {
            self::AppKey, self::PreviousKeys, self::AuditKey => 0,
            self::Artifacts => 10,
            self::ThemeAssets => 20,
            self::Database => 30,
            self::GrantKeypair, self::CertificateStore, self::EnvelopeDataKeys => 30,
            self::SearchIndex, self::FragmentCache, self::RenderedThemeCss, self::EdgeCertificateStore => null,
        };
    }

    /** What this member is, in an operator's words rather than a column name. */
    public function describes(): string
    {
        return match ($this) {
            self::Artifacts => 'the built documentation tree the edge serves',
            self::ThemeAssets => 'uploaded logos and favicons, re-encoded at upload',
            self::Database => 'every row: projects, versions, builds, policy, audit and the sealed secrets',
            self::AppKey => 'APP_KEY, the KEK every provider secret is wrapped under',
            self::PreviousKeys => 'APP_PREVIOUS_KEYS, which unwraps records sealed before the last rotation',
            self::AuditKey => 'DOCUP_AUDIT_KEY (k_audit), held outside APP_KEY so one stolen key cannot both read and re-chain the log',
            self::GrantKeypair => 'the Ed25519 grant keypair the edge verifies against',
            self::CertificateStore => 'uploaded and internally issued certificates, and the ACME account keys',
            self::EnvelopeDataKeys => 'the per-record data keys, each wrapped by the KEK',
            self::SearchIndex => 'the search index',
            self::FragmentCache => 'the build fragment cache',
            self::RenderedThemeCss => 'theme CSS compiled from the token definitions in the database',
            self::EdgeCertificateStore => "the edge's own ACME certificate store",
        };
    }

    /**
     * Why a `Derivable` member is absent, or what an `OperatorHeld` member
     * costs if it is lost. 🛑 `BackupSetTest` fails on an empty reason: "we
     * did not back it up" is a decision and has to read as one.
     */
    public function reason(): ?string
    {
        return match ($this) {
            /*
             * 🛑 Said as it is (RM-803, B31-7). With the default MySQL search
             * the index is the search_documents table, so it IS in the dump;
             * this said it was not, and named a command that did not exist.
             */
            self::SearchIndex => 'rebuilt by docup:search-index from the artifacts, which are backed up. With the default '
                .'MySQL search the index is the search_documents table, inside the database dump; with Meilisearch it is '
                .'outside the backup. Rebuild it after a restore either way, so it matches the restored policies',
            self::FragmentCache => 'a cache; a cold cache costs one slow build per component and never serves a wrong answer',
            self::RenderedThemeCss => 'recompiled from the token definitions in the database on first request',
            self::EdgeCertificateStore => 'ACME certificates re-issue on demand, and a restore to a different hostname has to re-issue anyway (the runbook)',
            self::AppKey => 'losing it makes every provider secret, certificate key and ACME account key permanently unrecoverable (§9.1.7)',
            self::PreviousKeys => 'losing it strands any record not yet re-wrapped since the last rotation',
            self::AuditKey => 'losing it makes docup:audit:verify unable to verify anything; the log is still readable, and no longer provable',
            default => null,
        };
    }

    /** The environment variable an `OperatorHeld` member lives in. */
    public function variable(): ?string
    {
        return match ($this) {
            self::AppKey => 'APP_KEY',
            self::PreviousKeys => 'APP_PREVIOUS_KEYS',
            self::AuditKey => 'DOCUP_AUDIT_KEY',
            default => null,
        };
    }

    /** The archive path a `Copied` member is written to. */
    public function path(): ?string
    {
        return match ($this) {
            self::Artifacts => 'artifacts',
            self::ThemeAssets => 'theme-assets',
            self::Database => 'database.sql',
            default => null,
        };
    }

    /** @return list<self> every member, in restore order, derivable last */
    public static function inRestoreOrder(): array
    {
        $cases = self::cases();

        usort($cases, static fn (self $a, self $b): int => ($a->order() ?? PHP_INT_MAX) <=> ($b->order() ?? PHP_INT_MAX));

        return $cases;
    }

    /** @return list<self> */
    public static function ofKind(BackupKind $kind): array
    {
        return array_values(array_filter(
            self::inRestoreOrder(),
            static fn (self $item): bool => $item->kind() === $kind,
        ));
    }
}
