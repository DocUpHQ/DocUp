# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
#
# The DocUp application image (SPEC 8.1.12: published OCI images with a
# documented environment contract and stateless-app guarantees).
#
# FrankenPHP because caddy-intercept is the default edge driver (SPEC 11.3,
# ADR 0001): the application authorises and the edge moves the artifact bytes,
# and Caddy preserves the application's response headers through that handoff
# natively where nginx replaces the whole set.

# Composer gets a stage of its own, so that its image is named on a `FROM` line
# (Phase 39, CI-10). Dependabot reads only `FROM` lines, so the
# `COPY --from=composer:2` this replaces was pinned by nobody and updated by
# nobody. Only the one binary is copied out of it, further down.
FROM composer:2@sha256:faffbcaa22e8687143d4d26d474105f78a9ab13cd2835e3292b52d2768d75e50 AS composer

# 🛑 PINNED TO THE 8.5 LINE, not `latest`. Phase 30, 2026-12-05.
#
# `latest` moved to PHP 8.6.0 on 2026-11-24 and took every image build with it:
# 8.6 dropped the legacy Zend compatibility macros (`XtOffsetOf`, `zval_dtor`,
# `EMPTY_SWITCH_DEFAULT_CASE`, `ZEND_WRONG_PARAM_COUNT`), php-redis 6.3.0 still
# uses all four, and `install-php-extensions redis` therefore failed to compile.
# Five integration jobs went red on a branch that had not touched this file, and
# the error named a C macro rather than a base image — which is why this comment
# names it here, where the next person looks.
#
# A MINOR version is the thing that may not arrive by itself: it is a language
# upgrade, it is what SPEC 11.1 pins, and it belongs in a diff somebody read.
#
# 🛑 Since Phase 39 the patch level does not arrive by itself either (CI-10,
# §9.3.6). The digest fixes the bytes, and the tag says which line they came
# from. Until then an 8.5 security release arrived without a commit, and so
# would anything else pushed under the tag. Now a moved tag is a Dependabot
# pull request, which the gate and the image scan see before anything ships it.
# Resolved on 2026-12-10 with `docker buildx imagetools inspect`. That prints
# the digest of the multi-platform index the tag names, not of one platform's
# image.
FROM dunglas/frankenphp:1-php8.5@sha256:5d79780df5aabf790f6812481b2515a209a5a9a16d6a9515b7e727f3a1dc30f7

# PHP 8.4.1 is the floor (SPEC 11.1, ADR 0007): Dom\HTMLDocument is a
# language-level requirement of the SPEC 8.16.3 section extractor and is absent
# in 8.3, symfony/process 8.1.9 requires >=8.4.1, and Pest 5 requires >=8.4.
# The pinned tag ships 8.5.x, which satisfies the floor — and because it is
# pinned, that sentence stays true rather than being true on the day it was
# written. An earlier version of this comment said "currently ships 8.5.x" over
# a `latest` tag; that is the assumption 8.6.0 falsified.

# `install-php-extensions` ships in the FrankenPHP image.
#
# Each extension is here because something in the specification needs it, and
# nothing is here speculatively - an unused extension is attack surface:
#   pdo_mysql  MySQL 8.4 is the datastore (SPEC 11.1)
#   intl       locale-aware comparison and IDNA for SPEC 8.10.7 hostnames
#   zip        artifact ingestion (SPEC 8.8.2) and offline formats (SPEC 8.4.5)
#   gd         server-side raster re-encoding to strip metadata (SPEC 8.14.11)
#   bcmath     arbitrary-precision arithmetic for quota accounting
#   sodium     Ed25519 grant tokens (SPEC 8.12.11)
#   pcntl      queue workers and the build runner (SPEC 8.5.13)
#   opcache    production throughput
#   redis      Valkey is mandatory (SPEC 11.1)
#   pcov       coverage measurement (SPEC 8.9.1, SPEC 9.4)
#   ldap       SPEC 8.12.4's `ldap` driver (Phase 26b)
#
# 🛑 `ldap` is in the IMAGE and a composer `suggest`, which is not a
# contradiction. SPEC 11.2's original plan was `directorytree/ldaprecord` as a
# library with the extension suggested; that library declares `ext-ldap` in its
# own `require`, so the suggestion was unreachable — amended in place, Phase 26b.
# DocUp now calls `ldap_*` directly behind its own final boundary, so an
# installation that never configures LDAP resolves and runs without the
# extension, while the shipped container has it and the driver works out of the
# box. The driver's probe names the extension when it is absent.
RUN install-php-extensions \
        pdo_mysql \
        intl \
        zip \
        gd \
        bcmath \
        sodium \
        pcntl \
        opcache \
        redis \
        pcov \
        ldap \
    && rm -rf /var/lib/apt/lists/*

# 🛑 pcov is INSTALLED and DISABLED (SPEC 8.9.1, SPEC 9.4).
#
# SPEC 8.9.1 requires the resolver to sustain >=95% branch coverage and >=80%
# mutation score, and neither can be claimed without a coverage driver. Phase 04
# could not measure its own exit criterion until this line existed.
#
# Disabled by default because it is instrumentation: it costs nothing when off,
# and it must not be on for a normal test run or a production boot. Pest enables
# it per run with --coverage.
#
# pcov rather than Xdebug on purpose: far faster, and enough for line coverage.
# 🛑 It does NOT measure BRANCH coverage, which is what SPEC 8.9.1 asks for —
# that needs Xdebug. The gap is recorded in the build log rather than papered
# over by reporting line coverage as though it were branch coverage.
RUN echo "pcov.enabled=0" > /usr/local/etc/php/conf.d/20-pcov.ini

# 🛑 SPEC 8.21.6: the direct artifact upload API accepts a 1 GB archive.
#
# The image shipped PHP's defaults — upload_max_filesize=2M,
# post_max_size=8M — so the API rejected anything over 2 MB while
# documenting 1 GB. No test caught it: Laravel's UploadedFile(test: true)
# bypasses PHP's upload machinery, so the suite never exercised a real
# multipart body. Only a curl through the real edge found it.
#
# memory_limit stays at the default on purpose. A 1 GB upload must NOT be
# buffered in memory: PHP streams a multipart upload to a temporary file,
# and the ingestor then reads it in 256 KB chunks (SPEC 8.8.2). A limit
# well below the upload size is therefore evidence that neither holds the
# whole archive — the same argument ADR 0001 makes for the byte handoff.
#
# A test asserts these meet config('artifacts.caps.archive_bytes').
RUN { \
      echo "upload_max_filesize=1G"; \
      echo "post_max_size=1G"; \
    } > /usr/local/etc/php/conf.d/30-docup-uploads.ini
# 🛑 ASVS 5.0.0 V13.4.2: `X-Powered-By: PHP/8.5.11` on every response.
#
# Found by Phase 37's ASVS matrix, probing a running edge. The Caddyfile
# already strips `X-Powered-By` on the artifact handoff (§8.9.8's header set),
# which is the path that serves documentation — so the leak was only ever on
# the dashboard and API responses, which is exactly where nobody looked.
#
# It is a version banner, not a vulnerability: what it costs is that an
# attacker reads the patch level off a header instead of fingerprinting for
# it. The reason to turn it off anyway is that it is free, and that a
# published patch level turns a disclosed CVE into a target list.
#
# `expose_php` is a PHP_INI_SYSTEM setting and cannot be changed at runtime,
# so a test asserting `ini_get` reads Off is asserting the image built
# correctly rather than asserting the application remembered to.
RUN echo "expose_php=Off" > /usr/local/etc/php/conf.d/31-docup-no-banner.ini


# 🛑 SPEC 8.12.16: Laravel's ArgonHasher default is m=1024 KiB, roughly 19x
# below the OWASP floor. config/hashing.php overrides it; this ensures the
# extension that implements it is actually present, because a missing argon2
# would silently fall back to bcrypt.
RUN php -r 'exit(defined("PASSWORD_ARGON2ID") ? 0 : 1);' \
    || (echo "argon2id unavailable in this PHP build" && exit 1)

WORKDIR /app

# Composer is used at build time for a release image and is intentionally not
# left in the runtime image.
COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# The storage and cache directories must be writable; everything else is
# read-only in production, which keeps a compromised request handler from
# rewriting application code.
RUN mkdir -p /var/lib/docup/artifacts \
    && chown -R www-data:www-data /var/lib/docup

ENV SERVER_NAME=":80"
