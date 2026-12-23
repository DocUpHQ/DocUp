<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers;

use App\Access\CredentialScope;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\SecretToken;
use App\Support\Uuid;
use App\Unsafe\UnsafeMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * §8.12.16's share links and reader tokens: the only class that reads or writes
 * `reader_credentials`.
 *
 * 🛑 **Sole call site, asserted by an architecture test**, for the reason
 * `ReaderSessions` has one: four things can end a credential — revocation,
 * expiry, exhausted uses, and the binding leaving `active` — and a second
 * implementation is the kind that remembers three.
 *
 * ## 🛑 Why `DB::table` and not Eloquent
 *
 * The serving path reads these on a documentation origin, where no tenant
 * context is declared — a reader is not a tenant. `App\Access\ReaderPolicies`
 * and `App\Readers\ReaderSessions` both read their tables the same way and for
 * the same reason.
 */
final readonly class ReaderCredentials
{
    /**
     * 🛑 A cap per project, because every one is a URL that may still be in
     * somebody's bookmarks.
     *
     * Two hundred is generous for the use case §8.12.16 describes — a link per
     * client engagement — and bounded: without a cap, an integration minting a
     * link per page view would fill the table and make the revocation screen
     * unusable, which is the screen that matters.
     */
    public const int MAX_PER_PROJECT = 200;

    /**
     * The table, named here because this namespace is the only place allowed
     * to name it.
     *
     * 🛑 `ArchitectureTest::test_only_the_providers_namespace_reads_the_provider_tables()`
     * holds §8.12.2's sole-reader rule by forbidding the string anywhere else
     * — "a second reader of the provider tables is a second place a secret can
     * escape". §8.22.7 then requires §8.22.9's erasure to reach every column
     * classified as personal data, `reader_credentials.last_used_at` included,
     * and to be proved complete against that classification.
     *
     * Those two are only in conflict if the register names the table itself.
     * So it does not: `App\DataProtection\PersonalDataRegister` references
     * this constant, the name still has exactly one source, and the rule is
     * kept rather than exempted from.
     */
    public const string TABLE = 'reader_credentials';

    /**
     * The share cookie's lifetime when the credential carries no expiry.
     *
     * 🛑 Reachable only for a **reader token**: §8.12.16 makes a share link's
     * expiry mandatory and a database CHECK enforces it, so a `shared_link`
     * row always has one. A token is presented in a header and never converted
     * to a cookie, so this value is a floor that nothing currently uses — kept
     * because `resolve()` serves both kinds and returning null for one of them
     * would push the branch into every caller.
     */
    private const int DEFAULT_COOKIE_SECONDS = 3600;

    /**
     * The query parameter a share link arrives in (§8.12.16). Named here, with
     * the credentials it carries, so the commands and screens that print a
     * link and the middleware that reads one share a single spelling; see
     * `App\Http\Middleware\ConvertShareLink` for why it is not `token`.
     */
    public const string SHARE_PARAMETER = 'docup_share';

    /** @param  ReaderThrottle  $throttle  counts wrong passwords per credential and address */
    public function __construct(private ReaderThrottle $throttle) {}

    /**
     * Issue a credential and return its plaintext secret **once**.
     *
     * @param  'shared_link'|'reader_token'  $kind
     * @param  list<string>  $versionSlugs  empty means every version the rule admits
     * @param  list<string>  $pathPrefixes  empty means every path
     * @param  int|null  $expiresAt  unix seconds; 🛑 required for a share link
     * @param  string|null  $password  a share link's only (§8.12.16); an empty
     *                                 one is none
     * @param  bool  $forAgents  🛑 §8.24.8: also the `mcp` audience, so an AI
     *                           agent may present it. Off unless chosen.
     * @return array{id: string, secret: string}
     *
     * @throws BindingRefused
     */
    public function issue(
        Project $project,
        string $bindingId,
        string $kind,
        string $label,
        array $versionSlugs = [],
        array $pathPrefixes = [],
        ?int $expiresAt = null,
        ?int $maxUses = null,
        ?string $password = null,
        ?string $actorId = null,
        bool $forAgents = false,
    ): array {
        /*
         * 🛑 §8.1.5's "disable private-document sharing" (A-01).
         * First, because under the flag there is no kind of reader credential
         * this method could usefully issue.
         */
        if (UnsafeMode::SingleOrigin->isOn()) {
            throw BindingRefused::of(
                BindingRejection::SharingDisabled,
                'DOCUP_UNSAFE_SINGLE_ORIGIN disables private-document sharing (§8.1.5)',
            );
        }

        /*
         * 🛑 §8.12.16's mandatory expiry, refused here as well as by the
         * database CHECK. Two defences for one rule because they fail
         * differently: the CHECK cannot explain itself and this can, and the
         * CHECK survives a future writer who forgets this one.
         */
        if ($kind === 'shared_link' && $expiresAt === null) {
            throw BindingRefused::of(
                BindingRejection::ShareLinkNeedsExpiry,
                'a share link must expire (§8.12.16)',
            );
        }

        /*
         * An empty password is no password: stored as none, and audited as
         * none. The audit record once said `yes` for one, beside a row that
         * held no hash.
         */
        $password = $password === '' ? null : $password;

        /*
         * §8.12.16 puts a password on a share link, never on a reader token,
         * and the table holds the same rule
         * (`reader_credentials_password_on_link`). It is refused here, before
         * anything is read, because the table's refusal reaches an API caller
         * as a 500 rather than as a refusal it can read.
         */
        if ($kind === 'reader_token' && $password !== null) {
            throw BindingRefused::of(
                BindingRejection::ConfigInvalid,
                'a reader token takes no password; a password is for a share link (§8.12.16)',
            );
        }

        /*
         * 🛑 Nor a use limit, unless the token is for agents (RM-504). On a
         * documentation request a token is presented on every request and
         * nothing counts it, so a token issued with a limit of one worked
         * for ever while the Access page showed "0 / 1". Over MCP each agent
         * request is one use (§8.24.8, `ReaderTokenResolver`), so there the
         * limit means something and holds. Bound any other token by its
         * expiry and by revoking it.
         */
        if ($kind === 'reader_token' && $maxUses !== null && ! $forAgents) {
            throw BindingRefused::of(
                BindingRejection::ConfigInvalid,
                'a reader token takes a maximum number of uses only when it is for AI agents, whose every request is a use; give it an expiry, or revoke it (§8.12.16)',
            );
        }

        /*
         * 🛑 §8.24.8: only a reader token can carry the `mcp` audience. A
         * share link is a browser's cookie, and an agent that held one would
         * be reading as whoever the link was sent to.
         */
        if ($forAgents && $kind !== 'reader_token') {
            throw BindingRefused::of(
                BindingRejection::ConfigInvalid,
                'only a reader token can be used by AI agents; a share link cannot (§8.24.8)',
            );
        }

        $binding = DB::table('auth_provider_bindings')
            ->where('id', $bindingId)
            ->first(['id', 'shareable', 'type', 'state', 'scope_type', 'scope_id', 'organisation_id']);

        /*
         * 🛑 A binding the project can reach, and one of the credential's own kind.
         * An API request names the binding, and
         * an identifier from another organisation must be "no such binding",
         * never a credential minted against someone else's provider.
         */
        if ($binding === null || ! self::reaches($binding, $project)) {
            throw BindingRefused::of(BindingRejection::UnknownDriver, 'no such binding');
        }

        if ($binding->type !== $kind) {
            throw BindingRefused::of(
                BindingRejection::ConfigInvalid,
                'a '.$kind.' is issued against a '.$kind.' binding, not a '.$binding->type.' one',
            );
        }

        /*
         * 🛑 The `shareable` flag, default false. §8.12.16 gives a share link
         * mandatory expiry and a rate limiter; a binding nobody has considered
         * in those terms must not acquire a credential class by default.
         */
        if ($kind === 'shared_link' && $binding->shareable !== 1 && $binding->shareable !== true) {
            throw BindingRefused::of(
                BindingRejection::BindingNotShareable,
                'this binding is not marked shareable',
            );
        }

        /*
         * Live means usable: unrevoked, unexpired and with uses left. Counting
         * only the revocation, expired links, which the sweep keeps for thirty
         * days, filled the limit of 200 and refused a new link with a message
         * about live credentials (RM-788, B06-12).
         */
        $now = now()->format('Y-m-d H:i:s.v');
        $live = DB::table('reader_credentials')
            ->where('project_id', $project->id)
            ->whereNull('revoked_at')
            ->where(static fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->where(static fn ($q) => $q->whereNull('max_uses')->orWhereColumn('uses', '<', 'max_uses'))
            ->count();

        if ($live >= self::MAX_PER_PROJECT) {
            throw BindingRefused::of(
                BindingRejection::ConfigInvalid,
                'a project may hold at most '.self::MAX_PER_PROJECT.' live reader credentials',
            );
        }

        $secret = SecretToken::generate($kind === 'shared_link' ? 'docup_link' : 'docup_rtok');
        $id = Uuid::toBytes(Uuid::v7());

        /*
         * 🛑 The credential and its audit row commit together, or neither does
         * (§8.22.4). A busy audit chain left a live credential whose secret
         * nobody was shown (RM-788, B06-11).
         */
        DB::transaction(function () use ($id, $project, $bindingId, $kind, $label, $secret, $password, $versionSlugs, $pathPrefixes, $expiresAt, $maxUses, $forAgents, $actorId): void {
            DB::table('reader_credentials')->insert([
                'id' => $id,
                'organisation_id' => $project->organisation_id,
                'project_id' => $project->id,
                'binding_id' => $bindingId,
                'kind' => $kind,
                'label' => mb_substr($label, 0, 120),
                'secret_hash' => SecretToken::hash($secret),
                'secret_hash_prefix' => SecretToken::prefix($secret),
                /*
                 * 🛑 Argon2id for the link's password too, at the same floor.
                 * `Hash::make` reads `config/hashing.php`, which §8.12.16 requires
                 * to be overridden above Laravel's default — so there is one
                 * parameter set and `docup:doctor` checks it once.
                 */
                'password_hash' => $password === null ? null : Hash::make($password),
                /* Already lists by the signature's own type, so no `array_values`. */
                'version_selector' => (string) json_encode($versionSlugs),
                'path_patterns' => (string) json_encode($pathPrefixes),
                'expires_at' => $expiresAt === null ? null : date('Y-m-d H:i:s.v', $expiresAt),
                'max_uses' => $maxUses,
                'uses' => 0,
                // §8.24.8: `docs` always; `mcp` only by the issuer's explicit choice.
                'audiences' => $forAgents ? 'docs,mcp' : 'docs',
                'created_by' => $actorId,
                'created_at' => now()->format('Y-m-d H:i:s.v'),
                'updated_at' => now()->format('Y-m-d H:i:s.v'),
            ]);

            Audit::record(
                action: 'reader.credential.issued',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: (string) $project->organisation_id,
                actorId: $actorId,
                subjectType: 'reader_credential',
                subjectId: $id,
                /*
                 * 🛑 §8.22.5: identifiers and fixed vocabulary only. The secret is
                 * not here, the password is not here, and the label is not here —
                 * a label is operator-authored text and §8.22.5 keeps free text out
                 * of the chain.
                 */
                payload: [
                    'kind' => $kind,
                    'project' => Uuid::toText($project->id),
                    'expires' => $expiresAt === null ? 'never' : 'set',
                    'passworded' => $password === null ? 'no' : 'yes',
                    'audiences' => $forAgents ? 'docs,mcp' : 'docs',
                ],
            );
        });

        return ['id' => $id, 'secret' => $secret];
    }

    /**
     * Resolve a presented secret to a usable credential, or null.
     *
     * 🛑 **Four conditions, all of them here**, which is why this class is the
     * sole reader: revoked, expired, out of uses, and the binding not `active`.
     * A caller that checked three would be a caller that serves a revoked link
     * until it expires, or an expired one until it is revoked.
     *
     * 🛑 `$opened` (RM-503): a share link's uses are counted once, when it
     * is opened and becomes the reader's cookie, so a cookie presented later
     * is not refused because its own opening used the last one. Revocation,
     * expiry and the binding still hold on every request.
     *
     * @param  'shared_link'|'reader_token'  $kind
     * @param  string  $projectId  raw 16 bytes, from the resolved snapshot
     * @param  bool  $opened  true for a link this browser already opened, whose use is counted
     * @return array{id: string, bindingId: string, scope: CredentialScope, passworded: bool, expiresIn: int}|null
     */
    public function resolve(
        string $secret,
        string $kind,
        string $projectId,
        ?int $now = null,
        bool $opened = false,
    ): ?array {
        $now ??= time();

        $candidates = DB::table('reader_credentials')
            ->join(
                'auth_provider_bindings',
                'auth_provider_bindings.id',
                '=',
                'reader_credentials.binding_id',
            )
            ->where('reader_credentials.secret_hash_prefix', SecretToken::prefix($secret))
            ->where('reader_credentials.project_id', $projectId)
            ->where('reader_credentials.kind', $kind)
            ->whereNull('reader_credentials.revoked_at')
            ->limit(8)
            ->get([
                'reader_credentials.id',
                'reader_credentials.binding_id',
                'reader_credentials.secret_hash',
                'reader_credentials.password_hash',
                'reader_credentials.version_selector',
                'reader_credentials.path_patterns',
                'reader_credentials.expires_at',
                'reader_credentials.max_uses',
                'reader_credentials.uses',
                'auth_provider_bindings.state as binding_state',
            ]);

        foreach ($candidates as $row) {
            if (! is_string($row->secret_hash) || ! SecretToken::matches($secret, $row->secret_hash)) {
                continue;
            }

            /*
             * 🛑 The binding's state, checked on the credential's own path.
             * §8.12.19's `degraded` must deny, and a share link against a
             * degraded binding is not a way around that — a credential cannot
             * outlive the provider that authorises it.
             */
            if ($row->binding_state !== BindingState::Active->value) {
                return null;
            }

            if (is_string($row->expires_at) && strtotime((string) $row->expires_at) <= $now) {
                /* 🛑 §17's exit criterion: "An expired link 404s." */
                return null;
            }

            if (! $opened && $row->max_uses !== null && (int) $row->uses >= (int) $row->max_uses) {
                return null;
            }

            return [
                'id' => (string) $row->id,
                'bindingId' => (string) $row->binding_id,
                'scope' => self::scopeOf($projectId, $row),
                'passworded' => is_string($row->password_hash) && $row->password_hash !== '',
                /*
                 * 🛑 Seconds remaining, for §8.12.16's cookie. The expiry has
                 * already been checked above, so this is positive — but it is
                 * clamped anyway, because a clock moving between the check and
                 * here would otherwise produce a negative `Max-Age`, which a
                 * browser reads as "delete this cookie" and turns a working
                 * link into one that silently never converts.
                 */
                'expiresIn' => is_string($row->expires_at)
                    ? max((int) strtotime((string) $row->expires_at) - $now, 1)
                    : self::DEFAULT_COOKIE_SECONDS,
            ];
        }

        return null;
    }

    /**
     * A reader token presented to an agent endpoint (§8.24.8): the live
     * token of this organisation whose audiences include `$audience`, or null.
     *
     * 🛑 Verified by {@see self::resolve()}, so revocation, expiry, use
     * limits and the binding's state are decided exactly as for a
     * documentation origin. Here because this class is the sole reader of
     * the table (§8.12.2): a second reader is a second place a secret can
     * escape. A token of another organisation is never a candidate, and the
     * audience is checked on the verified credential, not on a sibling that
     * shares its hash prefix.
     *
     * @param  string  $organisationId  raw 16 bytes, the endpoint's organisation
     * @param  'mcp'  $audience
     * @return array{id: string, projectId: string}|null
     */
    public function resolveForAudience(
        #[\SensitiveParameter]
        string $secret,
        string $organisationId,
        string $audience,
        ?int $now = null,
    ): ?array {
        $candidates = DB::table('reader_credentials')
            ->where('secret_hash_prefix', SecretToken::prefix($secret))
            ->where('organisation_id', $organisationId)
            ->where('kind', 'reader_token')
            ->whereNull('revoked_at')
            ->whereRaw('FIND_IN_SET(?, audiences) > 0', [$audience])
            ->limit(8)
            ->get(['id', 'project_id']);

        foreach ($candidates as $row) {
            $credential = $this->resolve($secret, 'reader_token', (string) $row->project_id, $now);

            if ($credential !== null && hash_equals((string) $row->id, $credential['id'])) {
                return ['id' => $credential['id'], 'projectId' => (string) $row->project_id];
            }
        }

        return null;
    }

    /**
     * §8.12.19's human test login for a share-link or reader-token binding:
     * does this secret (and, for a passworded link, this password) belong to
     * a live credential **on this binding**? (RM-2.)
     *
     * The same hash, revocation, expiry and use-limit checks as
     * {@see self::resolve()}, kept in this class because it is the sole
     * reader of the table — with one difference, which is the point: the
     * binding must be in `verifying`, where `resolve()` requires `active`.
     * A test login is how a binding gets out of `verifying`, so it cannot
     * demand that the binding already has. It counts a use, because a test
     * credential is a credential and its limit is still its limit.
     *
     * @param  string  $bindingId  raw 16 bytes
     */
    public function presentsForTestLogin(
        string $secret,
        string $bindingId,
        ?string $password,
        ?string $address,
        ?int $now = null,
    ): bool {
        $now ??= time();

        $candidates = DB::table('reader_credentials')
            ->join('auth_provider_bindings', 'auth_provider_bindings.id', '=', 'reader_credentials.binding_id')
            ->where('reader_credentials.secret_hash_prefix', SecretToken::prefix($secret))
            ->where('reader_credentials.binding_id', $bindingId)
            ->whereNull('reader_credentials.revoked_at')
            ->limit(8)
            ->get([
                'reader_credentials.id',
                'reader_credentials.secret_hash',
                'reader_credentials.password_hash',
                'reader_credentials.expires_at',
                'reader_credentials.max_uses',
                'reader_credentials.uses',
                'auth_provider_bindings.state as binding_state',
            ]);

        foreach ($candidates as $row) {
            if (! is_string($row->secret_hash) || ! SecretToken::matches($secret, $row->secret_hash)) {
                continue;
            }

            if ($row->binding_state !== BindingState::Verifying->value) {
                return false;
            }

            if (is_string($row->expires_at) && strtotime((string) $row->expires_at) <= $now) {
                return false;
            }

            if ($row->max_uses !== null && (int) $row->uses >= (int) $row->max_uses) {
                return false;
            }

            if (is_string($row->password_hash) && $row->password_hash !== '') {
                if ($password === null || $password === '' || ! $this->passwordMatches((string) $row->id, $password, $address)) {
                    return false;
                }
            }

            return $this->countUse((string) $row->id, $now);
        }

        return false;
    }

    /**
     * The proof that this browser typed a share link's password (RM-505),
     * carried in the share cookie beside the secret.
     *
     * 🛑 A keyed digest of the credential and its own secret, so it proves
     * nothing for any other link and cannot be made without the application
     * key. It replaces a password read from the query string on every
     * request, which no page sent and which reached every proxy log. Nothing
     * about the credential is decided by it: {@see self::resolve()} still
     * checks revocation, expiry and the binding on every request.
     *
     * @param  string  $credentialId  raw 16 bytes
     */
    public static function passwordProof(string $credentialId, string $secret): string
    {
        $key = config('app.key');

        return rtrim(strtr(base64_encode(hash_hmac(
            'sha256',
            'share-password|'.bin2hex($credentialId).'|'.$secret,
            is_string($key) ? $key : '',
            true,
        )), '+/', '-_'), '=');
    }

    /**
     * Whether a presented proof is this link's own (RM-505).
     *
     * @param  string  $credentialId  raw 16 bytes
     */
    public static function passwordProven(string $credentialId, string $secret, ?string $proof): bool
    {
        return $proof !== null && $proof !== '' && hash_equals(self::passwordProof($credentialId, $secret), $proof);
    }

    /**
     * Check a share link's own password.
     *
     * 🛑 §8.12.16: "Share-link password attempts MUST be rate-limited with
     * lockout and timing-safe comparison." The lockout is checked **before**
     * the comparison, so a locked-out client's guess is never compared — doing
     * it afterwards would leak through timing the thing the lockout protects.
     *
     * @param  string  $credentialId  raw 16 bytes
     */
    public function passwordMatches(
        string $credentialId,
        string $submitted,
        ?string $address,
    ): bool {
        $key = 'credential:'.bin2hex($credentialId);

        if (! $this->throttle->permits($key, $address)) {
            return false;
        }

        $hash = DB::table('reader_credentials')
            ->where('id', $credentialId)
            ->value('password_hash');

        if (! is_string($hash) || $hash === '') {
            return false;
        }

        if (! Hash::check($submitted, $hash)) {
            $this->throttle->fail($key, $address);

            return false;
        }

        $this->throttle->succeed($key, $address);

        return true;
    }

    /**
     * Count a use, atomically.
     *
     * 🛑 One `UPDATE` with the guard in the `WHERE`, so `max_uses` is a limit
     * rather than a suggestion. A read-then-write would let two concurrent
     * requests both see `uses = 9` against a `max_uses` of 10 and both
     * proceed — which for a single-use link is the whole of its value lost.
     *
     * @param  string  $credentialId  raw 16 bytes
     * @return bool whether the use was counted; false means it was exhausted
     *              between {@see self::resolve()} and here
     */
    public function countUse(string $credentialId, ?int $now = null): bool
    {
        $now ??= time();

        return DB::table('reader_credentials')
            ->where('id', $credentialId)
            ->whereNull('revoked_at')
            ->where(function ($query): void {
                $query->whereNull('max_uses')->orWhereColumn('uses', '<', 'max_uses');
            })
            ->update([
                'uses' => DB::raw('`uses` + 1'),
                'last_used_at' => date('Y-m-d H:i:s.v', $now),
            ]) === 1;
    }

    /**
     * Revoke a credential.
     *
     * 🛑 No epoch bump. A credential is checked against the database on the
     * request that presents it, and no grant is minted where it admitted the
     * reader (RM-489): `ReaderResolver` refuses to mint when the satisfying
     * leaf carries a scope, so nothing derived from the credential can
     * outlive the revocation. The next presentation of a revoked secret
     * resolves to nothing.
     */
    public function revoke(string $credentialId, string $reason, ?string $actorId = null): bool
    {
        $row = DB::table('reader_credentials')
            ->where('id', $credentialId)
            ->first(['organisation_id', 'kind']);

        if ($row === null) {
            return false;
        }

        // 🛑 The revocation and its audit row commit together (§8.22.4; RM-788, B06-11).
        return DB::transaction(static function () use ($credentialId, $reason, $actorId, $row): bool {
            $affected = DB::table('reader_credentials')
                ->where('id', $credentialId)
                ->whereNull('revoked_at')
                ->update([
                    'revoked_at' => now()->format('Y-m-d H:i:s.v'),
                    'revoked_reason' => $reason,
                    'updated_at' => now()->format('Y-m-d H:i:s.v'),
                ]);

            if ($affected === 0) {
                return false;
            }

            Audit::record(
                action: 'reader.credential.revoked',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: is_string($row->organisation_id) ? $row->organisation_id : null,
                actorId: $actorId,
                subjectType: 'reader_credential',
                subjectId: $credentialId,
                payload: ['kind' => (string) $row->kind, 'reason' => $reason],
            );

            return true;
        });
    }

    /**
     * What an administrator calls each of these, and nothing else of them.
     *
     * @param  list<string>  $credentialIds  raw 16 bytes each
     * @return array<string, string> by id; a credential that is gone is absent
     */
    public function labelsOf(array $credentialIds): array
    {
        $labels = [];

        foreach ($credentialIds === [] ? [] : DB::table(self::TABLE)->whereIn('id', $credentialIds)->get(['id', 'label']) as $row) {
            $labels[(string) $row->id] = (string) $row->label;
        }

        return $labels;
    }

    /**
     * Delete credentials whose expiry passed long enough ago to be evidence of
     * nothing.
     *
     * 🛑 A grace period rather than an immediate delete, because an operator
     * asking "why did this link stop working" is asking about a link that has
     * just expired. Thirty days after expiry the row answers no question the
     * audit chain does not already answer.
     *
     * @return int rows removed
     */
    public function sweep(?int $now = null): int
    {
        $now ??= time();

        return DB::table('reader_credentials')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', date('Y-m-d H:i:s.v', $now - 30 * 86400))
            ->delete();
    }

    /**
     * 🛑 Keep share links and reader tokens on the version they were issued
     * for when its slug changes (RM-432). Called inside the rename's
     * transaction.
     *
     * A scope names slugs. Left alone, a link to `v2` stopped working when
     * `v2` was renamed, and opened whatever version was next given the slug.
     *
     * @param  string  $from  the slug the version had; `$version` already has the new one
     */
    public function followRename(ProjectVersion $version, string $from): void
    {
        $shared = ProjectVersion::query()
            ->where('project_id', $version->project_id)
            ->where('slug', $from)
            ->where('language', '!=', $version->language)
            ->exists();

        foreach (DB::table('reader_credentials')->where('project_id', $version->project_id)->lockForUpdate()->get(['id', 'version_selector']) as $row) {
            $slugs = self::stringList($row->version_selector ?? null);

            if (! in_array($from, $slugs, true)) {
                continue;
            }

            // A scope has no language, so where another language keeps the old slug the link still covers it.
            $kept = $shared ? $slugs : array_filter($slugs, static fn (string $slug): bool => $slug !== $from);

            DB::table('reader_credentials')->where('id', $row->id)->update([
                'version_selector' => (string) json_encode(array_values(array_unique([...$kept, $version->slug]))),
                'updated_at' => now()->format('Y-m-d H:i:s.v'),
            ]);
        }
    }

    /**
     * §8.12.16's "version and path scope", as §12.3's conjunct reads it.
     *
     * 🛑 Scoped to the **project** as well, always. A credential is issued
     * against one project, and §12.3's scope check compares the project id —
     * so a credential whose scope omitted it would be satisfied by a request
     * for another project that happened to share a version slug.
     */
    private static function scopeOf(string $projectId, object $row): CredentialScope
    {
        return new CredentialScope(
            projectId: $projectId,
            versionSlugs: self::stringList($row->version_selector ?? null),
            pathPrefixes: self::stringList($row->path_patterns ?? null),
        );
    }

    /**
     * 🛑 Fails to the **empty** list on anything uninterpretable, and the
     * direction is deliberate — but it is the *wider* one, so it needs saying.
     *
     * An empty scope means "every version" and "every path", which is wider
     * than a malformed row probably intended. The alternative — failing to a
     * scope that matches nothing — would make a credential silently stop
     * working while still resolving, which presents to the reader as a 404 on
     * a link that the dashboard shows as live.
     *
     * What makes the wide direction safe is that the scope is a **narrowing**
     * conjunct, not a granting one: §12.3 has already decided the reader is
     * admitted by a rule before the scope is applied. An empty scope therefore
     * means "as wide as the rule", never "wider than the rule".
     *
     * @return list<string>
     */
    private static function stringList(mixed $json): array
    {
        /*
         * Both columns are NOT NULL JSON, so a string always arrives. Anything
         * else, like anything that does not decode to a list, is no list.
         */
        $decoded = is_string($json) ? json_decode($json, true, 4) : null;

        if (! is_array($decoded)) {
            return [];
        }

        $out = [];

        foreach ($decoded as $entry) {
            if (is_string($entry) && $entry !== '') {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * Whether a binding applies to a project: its own, its organisation's, or
     * the installation's (§8.12.2's three scopes).
     */
    private static function reaches(\stdClass $binding, Project $project): bool
    {
        return match ($binding->scope_type ?? null) {
            'project' => $binding->scope_id === $project->id,
            'organisation' => $binding->organisation_id === $project->organisation_id,
            'installation' => true,
            default => false,
        };
    }

    /**
     * A project's credentials, revoked ones included, as rows, for the API. Here
     * because this namespace is the one reader of
     * `reader_credentials`; the presenter never answers a hash.
     *
     * @return list<\stdClass>
     */
    public function rowsForProject(Project $project): array
    {
        return array_values(DB::table('reader_credentials')
            ->where('project_id', $project->id)
            ->orderBy('created_at')
            ->get()
            ->all());
    }

    /**
     * One of a project's credentials, by its textual id or raw bytes, or null.
     */
    public function rowForProject(Project $project, string $reference): ?\stdClass
    {
        $id = Uuid::tryToBytes($reference);

        return $id === null ? null : DB::table('reader_credentials')
            ->where('id', $id)
            ->where('project_id', $project->id)
            ->first();
    }
}
