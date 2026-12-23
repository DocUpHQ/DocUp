<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Mtls;

use App\Auth\Providers\Drivers\MtlsDriver;

/**
 * 🛑 One forwarded client certificate, parsed — and the §8.12.18 boundary for
 * `mtls`: "Protocol validation MUST be framework-enforced, not
 * driver-optional."
 *
 * Every option a driver might want to weaken is absent from this class. There
 * is no `$skipValidity`, no `$allowSelfSigned`, no `$ignoreIssuer`. A
 * certificate either parses into this object or {@see self::parse()} throws, and
 * the three facts a binding pins — issuer, validity window, fingerprint — are
 * methods rather than flags, so the driver can ask and cannot excuse.
 *
 * ## 🛑 What this class can establish, and what it cannot
 *
 * **A certificate is a public document.** It is handed out in every handshake,
 * it is in certificate-transparency logs, and anybody who has ever seen one can
 * copy it byte for byte. Possession of the matching **private key** is what
 * identifies a reader, and that proof exists only inside the TLS handshake —
 * which in DocUp's topology happens at the terminator (§11.3: PHP never
 * terminates TLS).
 *
 * So this class verifies the certificate's **content** and
 * {@see MtlsRejection::HandshakeNotVouched} covers its **possession**,
 * by requiring the terminator to say so. That asymmetry is the whole honest
 * story of the `mtls` driver and {@see MtlsDriver}'s class note states what it
 * buys over `header_trust`.
 *
 * ## 🛑 Why the issuer is compared as a set of attributes
 *
 * An operator will copy the issuer DN from `openssl x509 -noout -issuer`, from
 * a Windows CA console, or from their terminator's log — and those three print
 * the same DN with the attributes in different orders and different spacing. A
 * string comparison would refuse a correct configuration for a cosmetic
 * reason, and the symptom is "nobody can read anything", which an operator
 * fixes by loosening whatever they can reach.
 *
 * So {@see self::issuerMatches()} compares normalised attribute **sets**:
 * attribute names upper-cased, values trimmed and case-folded, sorted. The
 * residual is that two DNs differing only in attribute order compare equal,
 * which no certificate authority produces — and which would in any case still
 * have to be signed by a CA the terminator trusts.
 */
final readonly class ClientCertificate
{
    /**
     * 🛑 A ceiling on the forwarded value, applied before OpenSSL sees it.
     *
     * A certificate with a 4096-bit key and a few extensions is under 2 KB;
     * 16 KB is room for an unusual one and a bound on what an attacker who can
     * reach a trusted hop can make this installation parse. Without it, the
     * header's own size limit — which belongs to the terminator, not to DocUp —
     * would be the only one.
     */
    private const int MAX_BYTES = 16384;

    /**
     * @param  string  $subjectDn  the full subject, normalised for display only
     * @param  string  $issuerDn  the full issuer, normalised for display only
     * @param  string|null  $commonName  the subject's `CN`, or null
     * @param  string|null  $emailAddress  the subject's `emailAddress`, or the
     *                                     first `email:` in the subject
     *                                     alternative name
     * @param  int  $validFrom  `notBefore`, as a Unix timestamp
     * @param  int  $validTo  `notAfter`, as a Unix timestamp
     * @param  string  $fingerprint  lower-case hex SHA-256 of the DER
     * @param  string  $serial  the serial number in hex, for an operator
     *                          matching a revocation list by eye
     * @param  array<string, string|list<string>>  $issuer  the issuer's
     *                                                      attributes as
     *                                                      OpenSSL reports them
     */
    private function __construct(
        public string $subjectDn,
        public string $issuerDn,
        public ?string $commonName,
        public ?string $emailAddress,
        public int $validFrom,
        public int $validTo,
        public string $fingerprint,
        public string $serial,
        private array $issuer,
    ) {}

    /**
     * Parse what the terminator forwarded.
     *
     * 🛑 The validity window is **not** checked here, and the omission is
     * deliberate: this method answers "is this a certificate", and
     * {@see self::assertCurrent()} answers "is it in date". Folding the two
     * would mean a parse failure and an expired certificate were the same
     * exception, and §8.12.23 treats them differently — one is a
     * misconfiguration that must not be reported to a reader, the other is a
     * credential the reader should be told to renew. See
     * {@see MtlsRejection}'s class note.
     *
     * @throws MtlsRefused
     */
    public static function parse(string $raw, CertificateFormat $format): self
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw MtlsRefused::of(
                MtlsRejection::Unparseable,
                'forwarded value exceeds '.self::MAX_BYTES.' bytes',
            );
        }

        $pem = self::toPem($raw, $format);

        /*
         * 🛑 Silenced, and the error reported as our own. OpenSSL's own
         * warnings reach the PHP error log with the offending bytes in them,
         * and the bytes came from a header.
         */
        $parsed = @openssl_x509_parse($pem);

        if (! is_array($parsed)) {
            throw MtlsRefused::of(
                MtlsRejection::Unparseable,
                'openssl could not read it as a certificate',
            );
        }

        $fingerprint = @openssl_x509_fingerprint($pem, 'sha256');

        if (! is_string($fingerprint) || $fingerprint === '') {
            /*
             * 🛑 Unreachable in practice — a certificate OpenSSL parsed will
             * fingerprint — and kept because the alternative is a `null`
             * fingerprint reaching an allowlist comparison, where "no
             * fingerprint" and "a fingerprint that did not match" would be one
             * value.
             */
            throw MtlsRefused::of(
                MtlsRejection::Unparseable,
                'the certificate parsed and would not fingerprint',
            );
        }

        $subject = self::attributes($parsed, 'subject');
        $issuer = self::attributes($parsed, 'issuer');

        return new self(
            subjectDn: self::dnOf($subject),
            issuerDn: self::dnOf($issuer),
            commonName: self::single($subject, 'CN', 'CN'),
            emailAddress: self::single($subject, 'emailAddress', 'emailAddress')
                ?? self::sanEmail($pem),
            validFrom: self::timestamp($parsed, 'validFrom_time_t'),
            validTo: self::timestamp($parsed, 'validTo_time_t'),
            fingerprint: strtolower($fingerprint),
            serial: self::stringOf($parsed, 'serialNumberHex'),
            issuer: $issuer,
        );
    }

    /**
     * 🛑 Refuse a certificate outside its validity window.
     *
     * Checked by DocUp as well as by the terminator, which looks redundant and
     * is not: the terminator's trust store and clock are configured separately
     * from DocUp's, and the case this catches is a terminator whose CRL fetch
     * or clock has drifted. It costs one comparison.
     *
     * @throws MtlsRefused
     */
    public function assertCurrent(int $now): void
    {
        if ($this->validTo < $now) {
            throw MtlsRefused::of(MtlsRejection::Expired, $this->serial);
        }

        if ($this->validFrom > $now) {
            throw MtlsRefused::of(MtlsRejection::NotYetValid, $this->serial);
        }
    }

    /**
     * Whether this certificate's issuer is the one a binding pinned.
     *
     * See the class note on why this is a set comparison. An unparseable
     * configured DN returns false rather than matching everything — the
     * difference between a gate that is wrong and a gate that is absent.
     */
    public function issuerMatches(string $configured): bool
    {
        $wanted = self::normaliseDn($configured);

        if ($wanted === '') {
            return false;
        }

        /*
         * 🛑 The certificate's own attributes, compared as pairs (RM-509).
         * Joined into text and split again, an issuer such as
         * `O=Acme\, Inc.` came apart at its comma and no configuration could
         * ever match it, and one value containing `,O=…` read as several
         * attributes.
         */
        return hash_equals($wanted, self::canonicalPairs($this->issuer));
    }

    /**
     * The subject value a binding's `subject_attribute` names.
     *
     * 🛑 Returns the certificate's raw value, which may be an email address.
     * Hashing it is {@see MtlsDriver}'s job and not this class's, because this
     * class is also what a probe and an operator-facing diagnostic read — and
     * §8.12.1's rule is about what is **stored and looked up**, not about what
     * is held for the length of one comparison.
     *
     * @throws MtlsRefused
     */
    public function subjectValue(string $attribute): string
    {
        $value = match ($attribute) {
            'common_name' => $this->commonName,
            'email' => $this->emailAddress,
            default => null,
        };

        if ($value === null || $value === '') {
            throw MtlsRefused::of(MtlsRejection::SubjectMissing, $attribute);
        }

        return $value;
    }

    /**
     * The forwarded value as PEM, whatever the terminator did to it.
     *
     * @throws MtlsRefused
     */
    private static function toPem(string $raw, CertificateFormat $format): string
    {
        $raw = trim($raw);

        if ($raw === '') {
            throw MtlsRefused::of(MtlsRejection::Unparseable, 'empty');
        }

        if ($format === CertificateFormat::EscapedPem) {
            /*
             * 🛑 `urldecode` rather than `rawurldecode`, because nginx escapes
             * with `%20` and never with `+` — and `rawurldecode` would leave a
             * literal `+` from the base64 alphabet alone, which is what we
             * want, while `urldecode` would turn it into a space. nginx does
             * not produce `+`-encoded spaces, so the two differ only on input
             * nginx cannot have sent.
             *
             * Measured rather than reasoned: base64 contains `+`, so the wrong
             * choice here corrupts roughly every other certificate and leaves
             * the rest working.
             */
            $raw = rawurldecode($raw);
        }

        /*
         * Strip the armour and every byte of whitespace, then re-wrap. One path
         * for all three formats: {@see CertificateFormat::DerBase64} simply has
         * no armour to strip, so a special case for it would only be a second
         * place to get this wrong. This is what makes
         * {@see CertificateFormat::Pem} tolerant of a terminator that folded
         * the newlines into tabs or spaces, and it leaves a correctly-formed
         * PEM unchanged.
         */
        $body = preg_replace('/-----(BEGIN|END) CERTIFICATE-----/', '', $raw) ?? '';
        $body = preg_replace('/\s+/', '', $body) ?? '';

        if ($body === '' || preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $body) !== 1) {
            throw MtlsRefused::of(
                MtlsRejection::Unparseable,
                'not base64 after decoding as '.$format->value,
            );
        }

        return "-----BEGIN CERTIFICATE-----\n"
            .chunk_split($body, 64, "\n")
            ."-----END CERTIFICATE-----\n";
    }

    /**
     * One section of `openssl_x509_parse()`'s output.
     *
     * 🛑 Values are `string|array` — OpenSSL returns an array when an attribute
     * appears more than once — and narrowing that is the whole reason this
     * method exists rather than an array access at each call site. A `CN` that
     * arrived as an array and was used as a string would be `"Array"`, compared
     * against a configured suffix, and would not match: a refusal reached by
     * accident.
     *
     * @param  array<array-key, mixed>  $parsed
     * @return array<string, string|list<string>>
     */
    private static function attributes(array $parsed, string $section): array
    {
        $raw = $parsed[$section] ?? null;

        if (! is_array($raw)) {
            return [];
        }

        $attributes = [];

        foreach ($raw as $attribute => $value) {
            if (! is_string($attribute) || $attribute === '') {
                continue;
            }

            if (is_string($value)) {
                $attributes[$attribute] = $value;

                continue;
            }

            if (! is_array($value)) {
                continue;
            }

            $many = [];

            foreach ($value as $one) {
                if (is_string($one) && $one !== '') {
                    $many[] = $one;
                }
            }

            if ($many !== []) {
                $attributes[$attribute] = $many;
            }
        }

        return $attributes;
    }

    /**
     * One attribute that must appear exactly once.
     *
     * 🛑 An attribute present twice is {@see MtlsRejection::SubjectAmbiguous}
     * rather than the first of the two. See that case's own note.
     *
     * @param  array<string, string|list<string>>  $attributes
     *
     * @throws MtlsRefused
     */
    private static function single(array $attributes, string $key, string $label): ?string
    {
        $value = $attributes[$key] ?? null;

        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            throw MtlsRefused::of(
                MtlsRejection::SubjectAmbiguous,
                $label.' appears '.count($value).' times',
            );
        }

        return $value === '' ? null : $value;
    }

    /**
     * The one e-mail address among the subject alternative names, read from
     * the certificate's own encoding (RM-508).
     *
     * Modern certificate authorities put the email in the SAN rather than in
     * the subject DN (RFC 5280 §4.2.1.6), so a certificate issued in the last
     * decade will have `emailAddress` nowhere else.
     *
     * 🛑 Decoded from the DER, never from OpenSSL's printed form. That form
     * joins every name with commas and escapes none, so a certificate
     * authority that let a holder choose a URI such as
     * `https://mallory.example/,email:ceo@acme.example` signed in whoever
     * held it as the CEO. Only `rfc822Name` entries count, and more than one
     * is ambiguous and refused, as a repeated subject attribute is.
     *
     * @throws MtlsRefused when the certificate names more than one address
     */
    private static function sanEmail(string $pem): ?string
    {
        $emails = self::sanEmails($pem);

        if (count($emails) > 1) {
            throw MtlsRefused::of(MtlsRejection::SubjectAmbiguous, 'more than one e-mail address in the subject alternative names');
        }

        return $emails[0] ?? null;
    }

    /**
     * Every `rfc822Name` of the subjectAltName extension (OID 2.5.29.17).
     *
     * Walks Certificate → tbsCertificate → [3] extensions, rather than
     * searching the bytes for the OID, which could match inside a name.
     *
     * @return list<string>
     */
    private static function sanEmails(string $pem): array
    {
        $body = preg_replace('/-----[^-]+-----|\s+/', '', $pem);
        $der = base64_decode(is_string($body) ? $body : '', true);

        if (! is_string($der) || $der === '') {
            return [];
        }

        $certificate = self::tlv($der, 0);
        $tbs = $certificate === null ? null : self::tlv($der, $certificate[1]);

        if ($tbs === null) {
            return [];
        }

        foreach (self::children($der, $tbs) as $field) {
            if ($field[0] !== 0xA3) {
                continue;
            }

            $sequence = self::tlv($der, $field[1]);

            foreach ($sequence === null ? [] : self::children($der, $sequence) as $extension) {
                $parts = self::children($der, $extension);

                if ($parts === [] || substr($der, $parts[0][1], $parts[0][2]) !== "\x55\x1D\x11") {
                    continue;
                }

                $value = $parts[array_key_last($parts)];
                $names = self::tlv($der, $value[1]);
                $emails = [];

                foreach ($names === null ? [] : self::children($der, $names) as $name) {
                    if ($name[0] === 0x81) {
                        $emails[] = substr($der, $name[1], $name[2]);
                    }
                }

                return $emails;
            }
        }

        return [];
    }

    /**
     * One DER element at an offset: its tag, where its content starts, the
     * content's length, and where the next element starts. Null when it runs
     * past the end, which a forged length would.
     *
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    private static function tlv(string $der, int $at): ?array
    {
        $size = strlen($der);

        if ($at + 2 > $size) {
            return null;
        }

        $tag = ord($der[$at]);
        $length = ord($der[$at + 1]);
        $start = $at + 2;

        if ($length & 0x80) {
            $bytes = $length & 0x7F;

            if ($bytes === 0 || $bytes > 4 || $start + $bytes > $size) {
                return null;
            }

            $length = 0;

            for ($i = 0; $i < $bytes; $i++) {
                $length = ($length << 8) | ord($der[$start + $i]);
            }

            $start += $bytes;
        }

        return $start + $length > $size ? null : [$tag, $start, $length, $start + $length];
    }

    /**
     * The elements inside a constructed one.
     *
     * @param  array{0: int, 1: int, 2: int, 3: int}  $parent
     * @return list<array{0: int, 1: int, 2: int, 3: int}>
     */
    private static function children(string $der, array $parent): array
    {
        $children = [];
        $at = $parent[1];

        while ($at < $parent[3]) {
            $child = self::tlv($der, $at);

            if ($child === null || $child[3] > $parent[3]) {
                return $children;
            }

            $children[] = $child;
            $at = $child[3];
        }

        return $children;
    }

    /**
     * A distinguished name from OpenSSL's attribute array, for display.
     *
     * @param  array<string, string|list<string>>  $attributes
     */
    private static function dnOf(array $attributes): string
    {
        $pairs = [];

        foreach ($attributes as $attribute => $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                $pairs[] = strtoupper($attribute).'='.$one;
            }
        }

        return implode(',', $pairs);
    }

    /**
     * A configured distinguished name as a sorted, case-folded set of
     * attribute pairs, for comparison with {@see self::canonicalPairs()}.
     *
     * 🛑 Parsed, escapes undone, by {@see self::parseDn()} (RM-509). RFC 4514
     * escapes a comma inside a value as `\,`, and splitting on commas cut
     * `O=Corp\, Inc` in half. The certificate's side is never text at all.
     */
    private static function normaliseDn(string $dn): string
    {
        $pairs = self::parseDn(trim($dn));

        if ($pairs === null || $pairs === []) {
            /*
             * 🛑 The whole DN is refused, not one malformed attribute.
             * Dropping it would compare a shorter set against a longer one and
             * could only ever fail, for a reason the operator cannot see,
             * where an empty return makes the probe say the DN did not parse.
             */
            return '';
        }

        $canonical = [];

        foreach ($pairs as [$attribute, $value]) {
            $canonical[] = strtoupper($attribute)."\x1F".mb_strtolower($value);
        }

        sort($canonical);

        return implode("\x1E", $canonical);
    }

    /**
     * The certificate's own attributes in {@see self::normaliseDn()}'s form,
     * with no text in between to split (RM-509).
     *
     * @param  array<string, string|list<string>>  $attributes
     */
    private static function canonicalPairs(array $attributes): string
    {
        $canonical = [];

        foreach ($attributes as $attribute => $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                $canonical[] = strtoupper((string) $attribute)."\x1F".mb_strtolower(trim($one));
            }
        }

        sort($canonical);

        return implode("\x1E", $canonical);
    }

    /**
     * An RFC 4514 distinguished name as (attribute, value) pairs, or null
     * when it does not parse (RM-509).
     *
     * 🛑 Escapes are undone, not split on: `\,`, `\+`, `\"` and the rest, a
     * hex pair such as `\2C`, and a value in double quotes, as
     * `openssl x509 -nameopt RFC2253` and older tools print them. `,`, `;`
     * and `+` between unescaped attributes separate them.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private static function parseDn(string $dn): ?array
    {
        $pairs = [];
        $length = strlen($dn);
        $i = 0;

        while ($i < $length) {
            $equals = strpos($dn, '=', $i);

            if ($equals === false) {
                return null;
            }

            $attribute = trim(substr($dn, $i, $equals - $i));

            if ($attribute === '' || preg_match('/^[A-Za-z][A-Za-z0-9-]*$|^[0-9]+(\.[0-9]+)*$/', $attribute) !== 1) {
                return null;
            }

            $i = $equals + 1;

            while ($i < $length && $dn[$i] === ' ') {
                $i++;
            }

            $value = '';
            $quoted = $i < $length && $dn[$i] === '"';
            $i += $quoted ? 1 : 0;

            while ($i < $length) {
                $char = $dn[$i];

                if ($char === '\\' && $i + 1 < $length) {
                    $next = substr($dn, $i + 1, 2);

                    if (ctype_xdigit($next)) {
                        $value .= chr(((int) hexdec($next)) & 0xFF);
                        $i += 3;
                    } else {
                        $value .= $dn[$i + 1];
                        $i += 2;
                    }

                    continue;
                }

                if ($quoted && $char === '"') {
                    $quoted = false;
                    $i++;

                    continue;
                }

                if (! $quoted && ($char === ',' || $char === ';' || $char === '+')) {
                    break;
                }

                $value .= $char;
                $i++;
            }

            if ($quoted) {
                return null;
            }

            $pairs[] = [$attribute, trim($value)];
            $i++;
        }

        return $pairs;
    }

    /** @param  array<array-key, mixed>  $parsed */
    private static function timestamp(array $parsed, string $key): int
    {
        $value = $parsed[$key] ?? null;

        return is_int($value) ? $value : 0;
    }

    /** @param  array<array-key, mixed>  $parsed */
    private static function stringOf(array $parsed, string $key): string
    {
        $value = $parsed[$key] ?? null;

        return is_string($value) ? $value : '';
    }
}
