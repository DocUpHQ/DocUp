<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use App\Credentials\EnvelopeEncrypter;

/**
 * Every family of record sealed by §9.1.7's envelope cipher, in one place.
 *
 * 🛑 **The point of this enum is that it is exhaustive, and that CI proves it
 * is.** §15.2 asks whether `docup:keys:rotate` re-wraps data keys online, and
 * the answer is only worth anything if "all of them" is true. A sealed family
 * that nobody added here is not merely un-rotated: after a rotation it is the
 * only data still wrapped under the old KEK, so the operator retires the old
 * key — believing the rotation complete — and the records become
 * unrecoverable. The failure surfaces whenever that family is next read, which
 * for a certificate key is at renewal and for an IdP secret is at the next
 * reader sign-in.
 *
 * `tests/Feature/Operations/SealedRecordTest.php` fails when a new
 * `*Aad()` derivation appears in `app/` with no case here, which is the
 * tripwire that keeps the claim true.
 *
 * Each case carries what rotation needs and what the §15.2 re-entry procedure
 * needs: the table, what the payload is, and — for the day a key really is
 * lost — how an operator puts that family back by hand.
 */
enum SealedRecord: string
{
    case RepositoryCredentials = 'repository_credentials';
    case ComponentVariables = 'component_variables';
    case WebhookIntegrations = 'webhook_integrations';
    case WebhookEndpoints = 'webhook_endpoints';
    case Certificates = 'certificates';
    case AcmeAccounts = 'acme_accounts';
    case GrantSigningKeys = 'grant_signing_keys';
    case AuthProviderBindings = 'auth_provider_bindings';
    case TwoStepSignIn = 'users';
    case DirectoryEntries = 'reader_identities';

    /** The table holding the envelopes. Also this case's value. */
    public function table(): string
    {
        return $this->value;
    }

    /** What the sealed payload is, in an operator's terms. */
    public function holds(): string
    {
        return match ($this) {
            self::RepositoryCredentials => 'source-forge tokens',
            self::ComponentVariables => 'private build variables',
            self::WebhookIntegrations => 'incoming webhook signing secrets',
            self::WebhookEndpoints => 'outgoing webhook signing secrets',
            self::Certificates => 'TLS private keys',
            self::AcmeAccounts => 'ACME account keys',
            self::GrantSigningKeys => 'the Ed25519 grant signing keys',
            self::AuthProviderBindings => 'identity-provider client secrets',
            self::TwoStepSignIn => 'two-step sign-in secrets and recovery codes',
            self::DirectoryEntries => 'where each directory reader is in your LDAP directory',
        };
    }

    /** The specification section that creates these records. */
    public function section(): string
    {
        return match ($this) {
            self::RepositoryCredentials => '8.4.5',
            self::ComponentVariables => '8.5.25',
            self::WebhookIntegrations => '8.19.3',
            self::WebhookEndpoints => '8.19.4',
            self::Certificates => '8.10.14',
            self::AcmeAccounts => '8.10.12',
            self::GrantSigningKeys => '8.12.11',
            self::AuthProviderBindings => '8.12.18',
            self::TwoStepSignIn => '8.13.4',
            self::DirectoryEntries => '8.12.4',
        };
    }

    /**
     * How an operator restores this family by hand when no key opens it.
     *
     * 🛑 This is §15.2's "re-enter all IdP secrets" procedure, held beside the
     * family it belongs to rather than only in prose. A runbook kept somewhere
     * else goes stale the first time a family is added; `docup:keys:rotate`
     * prints these lines from here, so the instruction an operator reads at
     * the moment of the incident is generated from the same list the rotation
     * walked.
     *
     * Each one is a REPLACEMENT, never a recovery: the plaintext is gone, and
     * saying so plainly is the difference between an operator re-issuing a
     * token and an operator spending a day trying to decrypt one.
     */
    public function reentry(): string
    {
        return match ($this) {
            self::RepositoryCredentials => 'issue a new token at the forge and re-add the credential; '
                .'the old one should be revoked there, since DocUp can no longer tell you what it was',
            self::ComponentVariables => 're-enter each private variable through the API, PUT /api/v3/components/{component}/variables/{name}; '
                .'the variable NAMES survive in plaintext, so the list of what to re-enter is intact',
            self::WebhookIntegrations => 'rotate the integration, then paste the new secret into the forge webhook settings',
            self::WebhookEndpoints => 'rotate the endpoint, then give the new secret to whoever verifies the signature',
            self::Certificates => 'let ACME re-issue, or upload the certificate and key again from your own copy; '
                .'the chain is stored in plaintext but the private key is not',
            self::AcmeAccounts => 'deactivate nothing and simply register a new account; '
                .'an ACME account key is not worth recovering and the authority will issue against a new one',
            // RM-755: twice. The first run only publishes a pending key and the lost one keeps signing.
            self::GrantSigningKeys => 'run docup:readers:rotate, wait the JWKS cache window it prints, and run it again, '
                .'because the first run only publishes the new key; check with --status that it is active. '
                .'Every reader session signed by the lost key is invalidated and readers sign in again',
            self::AuthProviderBindings => 're-enter the client secret from the identity provider console; '
                .'the client ID, the realm and the mappings are plaintext and survive',
            self::TwoStepSignIn => 'run docup:users:reset-two-step for each person it concerns; '
                .'they sign in with their password and set up a new secret',
            self::DirectoryEntries => 'nothing to enter: a new entry is recorded when the reader next signs in; '
                .'until then their directory groups lapse',
        };
    }

    /**
     * The envelope column groups on this table, each rotated independently.
     *
     * 🛑 `webhook_endpoints` carries TWO, because §8.19.4 keeps the previous
     * secret alive through a rollover window so a receiver that has not
     * redeployed yet still verifies. A rotation that re-wrapped only the
     * current envelope would leave the previous one under the retired KEK, and
     * the symptom would be a receiver rejecting signatures during the exact
     * window the overlap exists to protect.
     *
     * @return list<array{prefix: string, version: string, fingerprint: string, wrapped: string, ciphertext: string}>
     */
    public function envelopes(): array
    {
        $current = [
            'prefix' => '',
            'version' => 'envelope_version',
            'fingerprint' => 'kek_fingerprint',
            'wrapped' => 'wrapped_key',
            'ciphertext' => 'ciphertext',
        ];

        if ($this->packedColumns() !== []) {
            return [];
        }

        if ($this !== self::WebhookEndpoints) {
            return [$current];
        }

        return [$current, [
            'prefix' => 'previous_',
            'version' => 'previous_envelope_version',
            'fingerprint' => 'previous_kek_fingerprint',
            'wrapped' => 'previous_wrapped_key',
            'ciphertext' => 'previous_ciphertext',
        ]];
    }

    /**
     * The columns that each hold a whole envelope as one string.
     *
     * These are the columns sealed through {@see EnvelopeEncrypter}, where the
     * framework owns the schema and gives one column to one value. A family
     * has these or {@see envelopes()}, never both.
     *
     * @return list<string>
     */
    public function packedColumns(): array
    {
        return match ($this) {
            self::TwoStepSignIn => ['two_factor_secret', 'two_factor_recovery_codes'],
            self::DirectoryEntries => ['sealed_directory_dn'],
            default => [],
        };
    }

    /**
     * The columns, besides the envelope, that this family's AAD is built from.
     *
     * @return list<string>
     */
    public function aadColumns(): array
    {
        return match ($this) {
            self::RepositoryCredentials => ['organisation_id', 'kind'],
            self::ComponentVariables => ['organisation_id', 'component_id', 'name'],
            self::WebhookIntegrations => ['organisation_id', 'repository_id'],
            self::WebhookEndpoints => ['organisation_id'],
            self::Certificates => ['host', 'fingerprint'],
            self::AcmeAccounts, self::GrantSigningKeys, self::AuthProviderBindings,
            self::TwoStepSignIn, self::DirectoryEntries => [],
        };
    }

    /**
     * The column the AAD's own identifier is read from.
     *
     * §8.12.11 binds a grant signing key by its `kid` rather than its primary
     * key, because the `kid` is what appears in a signed token and is therefore
     * the identifier the verifier knows.
     */
    public function identifierColumn(): string
    {
        return $this === self::GrantSigningKeys ? 'kid' : 'id';
    }
}
