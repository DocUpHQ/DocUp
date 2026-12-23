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
# (CI-10). Dependabot reads only `FROM` lines, so the
# `COPY --from=composer:2` this replaces was pinned by nobody and updated by
# nobody. Only the one binary is copied out of it, further down.
#
# 🛑 This digest is Composer 2.11.3, and every CI job's setup-php names the
# same exact version (`tools: composer:2.11.3`), which WorkflowSupplyChainTest
# holds equal to this line: `composer:v2` floated to whatever was newest on
# the day (RM-776, B45-9). Moving the digest means moving both.
FROM composer:2@sha256:faffbcaa22e8687143d4d26d474105f78a9ab13cd2835e3292b52d2768d75e50 AS composer

# 🛑 PINNED TO THE 8.5 LINE, not `latest` (2026-12-05).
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
# 🛑 Since CI-10 the patch level does not arrive by itself either
# (§9.3.6). The digest fixes the bytes, and the tag says which line they came
# from. Until then an 8.5 security release arrived without a commit, and so
# would anything else pushed under the tag. Now a moved tag is a Dependabot
# pull request, which the gate and the image scan see before anything ships it.
# Resolved with `docker buildx imagetools inspect`, which prints the digest of
# the multi-platform index the tag names, not of one platform's image. Last
# moved on 2026-12-18 to FrankenPHP 1.14.2 (PHP 8.5.14, Caddy 2.11.9), the
# first build with Go 1.27.5 and golang.org/x/net 0.65.0, which fix the six Go
# advisories accepted in .trivyignore.yaml until then (RM-290).
FROM dunglas/frankenphp:1-php8.5@sha256:5dfb1f8d72fb9bc7eda424708b2cd75ea5fe8bece3db4da855c1250afd16c08c AS base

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
#   ldap       SPEC 8.12.4's `ldap` driver
#
# 🛑 `ldap` is in the IMAGE and a composer `suggest`, which is not a
# contradiction. SPEC 11.2's original plan was `directorytree/ldaprecord` as a
# library with the extension suggested; that library declares `ext-ldap` in its
# own `require`, so the suggestion was unreachable, and §11.2 is amended in place.
# DocUp now calls `ldap_*` directly behind its own final boundary, so an
# installation that never configures LDAP resolves and runs without the
# extension, while the shipped container has it and the driver works out of the
# box. The driver's probe names the extension when it is absent.
#
# 🛑 `redis` and `pcov` come from their own GitHub repositories, each at the
# commit its release tag names: 6.3.0 and 1.0.12 (§9.3.6, RM-306). By name they
# come from pecl.php.net, at whatever version it calls current that day, and on
# a day it answers HTTP 500 nobody can build DocUp. A commit also fixes the
# source, which a version number does not. Dockerfile.fpm names the same two.
# GitHub's copy of redis carries no liblzf, which install-php-extensions asks
# for, so the two are built by PHP's own tool. DocUp compresses nothing it
# sends to Valkey.
#
# 🛑 The base image's record of which packages it installed only as
# dependencies is saved first and put back afterwards (CI-10).
# install-php-extensions ends by reinstalling, by name, every package it found
# installed, and apt then takes each of them for one somebody asked for. The
# purge below removes the compiler's dependencies only because apt still knows
# them for what they are. Without this, purging the compiler left the kernel
# headers in this image (checked against it on 2026-12-11).
RUN apt-mark showauto > /tmp/base-auto \
    && install-php-extensions \
        pdo_mysql \
        intl \
        zip \
        gd \
        bcmath \
        sodium \
        pcntl \
        opcache \
        ldap \
    && for source in \
        redis=phpredis/phpredis/tar.gz/df4fab2de7fc327c54c94a13af2b9542e4fbd720 \
        pcov=krakjoe/pcov/tar.gz/e16c08e14da0a74fd19e2e14960382bc8f28292d \
    ; do \
        mkdir -p "/usr/src/php/ext/${source%%=*}" \
        && curl -fsSL --proto '=https' --retry 5 -o /tmp/source.tar.gz "https://codeload.github.com/${source#*=}" \
        && tar -xzf /tmp/source.tar.gz --strip-components=1 -C "/usr/src/php/ext/${source%%=*}" \
        || exit 1; \
    done \
    && docker-php-ext-install -j"$(nproc)" redis pcov \
    && docker-php-source delete \
    && rm -f /tmp/source.tar.gz \
    && xargs -r apt-mark auto < /tmp/base-auto > /dev/null \
    && rm -f /tmp/base-auto \
    && rm -rf /var/lib/apt/lists/*

# 🛑 The compiler leaves with the build (CI-10, §9.3.6).
#
# The base keeps the toolchain that compiling an extension needs, its
# PHPIZE_DEPS, and so did this image, though nothing in it runs while DocUp
# serves. Those packages were 166 of the 168 findings in the first image scan
# (run 48678841255), the one CRITICAL (CVE-2026-139281) among them: the kernel
# headers, `linux-libc-dev`, which come in with the C library's headers. The
# names are the base's PHPIZE_DEPS with `libc6-dev` for its `libc-dev`, which
# is only a name `libc6-dev` provides: apt purges nothing for such a name, and
# exits 0. An extension added later goes in the list above, while the
# compiler is still here.
#
# First every library the built extensions load is marked as wanted, so the
# purge cannot take one with it: ldd lists the shared objects each extension
# loads, and dpkg names the package that owns each file. The official PHP image
# keeps PHP's own libraries the same way. The assertion below is what makes a
# library this misses a failed build, rather than an extension that cannot
# load.
#
# 🛑 Then eight packages are upgraded by name from trixie-security, because no
# newer base carries their fixes yet. On 2026-12-11 both application bases
# still resolved to the digests pinned on 2026-12-10, and both were built
# before glibc's fix (DSA-6693-1, 2026-12-08). In this image
# install-php-extensions had already upgraded OpenSSL and zstd: each
# development package it builds against is the archive's newest, and requires
# its library at the same version. That is a side effect, not a decision, so
# they are named here as well, and Dockerfile.fpm names the same eight. After
# the purge nothing else from glibc, OpenSSL or zstd is installed, and nothing
# installed requires one of the eight at its old version. `passwd` and
# `login.defs` are shadow's, for CVE-2026-150246 (RM-290).
#
# What that costs: these eight come from the archive on the day of the build,
# not from the reviewed digest. That is the trade workflow-lint.yml already
# accepts for every unpinned apt package (DL3008): apt checks Debian's
# signatures, and the image scan reads what each build installed. They are
# named rather than taken with `apt-get upgrade`, so the image moves off the
# reviewed digest only where a scan found a fix. `--only-upgrade` skips any of
# them that is not installed rather than installing it. Once Dependabot moves
# both bases to builds that carry these versions, the upgrade does nothing and
# the names can come out.
#
# `pipefail` from here on, so a failure anywhere in a pipe fails the build and
# not only one in its last command. An image built FROM this one inherits the
# shell, and so do the stages below that start from it.
SHELL ["/bin/bash", "-o", "pipefail", "-c"]

RUN find "$(php-config --extension-dir)" -name '*.so' -exec ldd '{}' + \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u \
        | xargs -r dpkg-query --search \
        | cut -d: -f1 \
        | sort -u \
        | xargs -r apt-mark manual \
    && apt-get purge -y --auto-remove \
        autoconf \
        dpkg-dev \
        file \
        g++ \
        gcc \
        libc6-dev \
        make \
        pkg-config \
        re2c \
    && apt-get update \
    && apt-get install -y --no-install-recommends --only-upgrade \
        libc6 \
        libc-bin \
        libssl3t64 \
        openssl \
        openssl-provider-legacy \
        libzstd1 \
        passwd \
        login.defs \
    && rm -rf /var/lib/apt/lists/*

# 🛑 Asserted rather than assumed, as Dockerfile.fpm asserts its own build:
# every extension installed above still loads now that the purge has run, and
# the FrankenPHP binary still runs. A library the purge took shows up otherwise
# as a warning at boot and an extension missing in production. And the kernel
# headers are gone, which is what the purge is for: the restored marks are what
# make it remove them, and a change in install-php-extensions could undo that
# without failing anything else here. `grep` reads the whole list rather than
# stopping with `-q`, for the reason Dockerfile.fpm gives.
RUN set -eux; \
    for ext in pdo_mysql intl zip gd bcmath sodium pcntl redis pcov ldap; do \
        php -m | grep -xF "$ext" >/dev/null \
            || (echo "missing from the application image: $ext" && exit 1); \
    done; \
    php -m | grep -xF "Zend OPcache" >/dev/null \
        || (echo "opcache missing from the application image" && exit 1); \
    test ! -e /usr/include/linux \
        || (echo "the kernel headers are still in the application image" && exit 1); \
    frankenphp version

# 🛑 pcov is INSTALLED and DISABLED (SPEC 8.9.1, SPEC 9.4).
#
# SPEC 8.9.1 requires the resolver to sustain >=95% branch coverage and >=80%
# mutation score, and neither can be measured without a coverage driver.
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

# 🛑 SPEC 8.19.6: the direct artifact upload API accepts a 1 GB archive.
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
# Found by the ASVS matrix, probing a running edge. The Caddyfile strips
# `X-Powered-By` on the artifact handoff (§8.9.8's header set), which is the
# path that serves documentation, so without this the leak is on the dashboard
# and API responses, which is exactly where nobody looks.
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

# 🛑 The file capability goes (RM-29, §11.2). The base sets
# `cap_net_bind_service` on the binary so that a non-root user may bind port
# 80. compose.yaml drops every capability, and the kernel refuses to execute a
# file that asks for one its container may not have. Nothing is lost: Docker
# lets any user inside a container bind any port
# (`net.ipv4.ip_unprivileged_port_start=0`).
RUN setcap -r /usr/local/bin/frankenphp

# The volumes' mount points, owned by the user that writes them. Docker copies
# the image's ownership into a NEW named volume, so this is what makes a first
# `docker compose up` work without a chown. The spool's directories are made
# here for the same reason: whichever of the worker and the runner started
# first used to create them, and one made by the runner, as root with mode
# 0750, is one the worker cannot open.
RUN mkdir -p \
        /var/lib/docup/artifacts \
        /var/lib/docup/backups \
        /var/lib/docup/audit \
        /var/lib/docup/spool/tmp \
        /var/lib/docup/spool/inbox \
        /var/lib/docup/spool/claimed \
        /var/lib/docup/spool/outbox \
        /var/lib/docup/spool/cred \
        /var/lib/docup/spool/live \
        /var/lib/docup/spool/cancel \
        /data/caddy \
        /config/caddy \
    && chmod 0750 /var/lib/docup/spool/* \
    && chmod 0700 /var/lib/docup/spool/cred \
    && chown -R www-data:www-data /var/lib/docup /data /config

WORKDIR /app

ENV SERVER_NAME=":80"

# ---------------------------------------------------------------------------
# `source`: for a checkout, never for an installation.
#
# compose.source.yaml mounts the working tree over /app in this one, for
# development and for CI, whose suites need the tests and the development
# dependencies. It has Composer because the tree's `vendor/` is installed from
# inside it, and it runs as root because the mounted files belong to whoever
# cloned them. It is never published.
# ---------------------------------------------------------------------------
FROM base AS source

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

# The Docker client, from Docker's own repository, in a stage of its own so
# that neither apt's lists nor the key tooling reach an image. Only the runner
# copies it out.
#
# 🛑 The signing key is checked before apt is told to trust it
# (CI-10). apt trusts every key in a `signed-by` file, so until this check,
# whatever download.docker.com served, or whatever answered in its place,
# chose the key for this client and for every later update of it. The
# fingerprint is the one Docker's own Debian install page published for this
# key (docker/docs, install/linux/docker-ce/debian.md, 2019), before that page
# stopped asking readers to check it. The file must hold exactly one primary
# key, and it must be that one, because a second key would be trusted as fully
# as the first. If Docker rotates the key, this build fails, and that is
# intended: trusting a new key is a decision for a person to make.
#
# The fingerprint is written into the RUN, not taken from an ARG: a build
# argument can be overridden on the command line (`--build-arg`), and the
# key apt trusts must not be one flag away from a stranger's. Trivy's DS-0031
# also read the ARG's name as a secret; the value is public, Docker's own.
#
# The release name comes from /etc/os-release, read here rather than sourced
# so the line says where the value comes from.
FROM base AS docker-client

RUN apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates curl gnupg \
 && install -m 0755 -d /etc/apt/keyrings \
 && curl -fsSL --proto '=https' https://download.docker.com/linux/debian/gpg -o /etc/apt/keyrings/docker.asc \
 && GNUPGHOME="$(mktemp -d)" \
 && export GNUPGHOME \
 && fingerprint=9DC858229FC7DD38854AE2D88D81803C0EBFCD88 \
 && gpg --batch --with-colons --with-fingerprint --show-keys /etc/apt/keyrings/docker.asc > "$GNUPGHOME/served" \
 && primary="$(awk -F: '$1 == "pub" { want = 1; next } $1 == "fpr" && want { print $10; want = 0 }' "$GNUPGHOME/served")" \
 && rm -rf "$GNUPGHOME" \
 && if [ "$primary" != "$fingerprint" ]; then \
      echo "download.docker.com served a key other than ${fingerprint}: ${primary:-no key at all}" >&2; \
      exit 1; \
    fi \
 && chmod a+r /etc/apt/keyrings/docker.asc \
 && codename="$(awk -F= '$1 == "VERSION_CODENAME" { gsub(/"/, "", $2); print $2 }' /etc/os-release)" \
 && test -n "$codename" \
 && echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/debian ${codename} stable" > /etc/apt/sources.list.d/docker.list \
 && apt-get update \
 && apt-get install -y --no-install-recommends docker-ce-cli \
 && apt-get purge -y --auto-remove gnupg \
 && rm -rf /var/lib/apt/lists/*

# ---------------------------------------------------------------------------
# `runner-source`: the runner for a checkout, as `source` is the application.
# ---------------------------------------------------------------------------
FROM source AS runner-source

COPY --from=docker-client /usr/bin/docker /usr/local/bin/docker

RUN docker --version && test ! -S /var/run/docker.sock

# ---------------------------------------------------------------------------
# `assets`: the dashboard's and the reader chrome's compiled CSS and JavaScript.
# ---------------------------------------------------------------------------
FROM node:24-alpine3.24@sha256:0a86784c21bbebb1d901d01fcfb06659da580c0d7e81a712d93e4fa2fb3a89f0 AS assets

WORKDIR /app

COPY .npmrc package.json package-lock.json ./
# Swagger UI depends on @scarf/scarf, whose install script reports the
# install to Scarf. package.json's scarfSettings already turns it off; this
# says so to the script directly as well (SPEC 8.23.5's "no third party").
# And --ignore-scripts runs no package's install script at all (RM-380): only
# Scarf's and fsevents' (macOS only) exist in the lock, and the build needs
# neither.
ENV SCARF_ANALYTICS=false
RUN npm ci --ignore-scripts --no-audit --no-fund

# Tailwind reads class names out of the templates, so it needs `resources`
# whole, and nothing else of the tree.
COPY vite.config.js ./
COPY resources ./resources
RUN npm run build

# ---------------------------------------------------------------------------
# `code`: the tree an installation runs, with its production dependencies.
# ---------------------------------------------------------------------------
FROM source AS code

# The dependencies first, so that a change to DocUp's own code does not
# install them again. No script and no plugin runs here: the code they would
# run against is not in the stage yet.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-progress --no-scripts --no-autoloader

# What may enter is `.dockerignore`'s list, which refuses everything it does
# not name, so a `.env` or a key beside the Dockerfile cannot be copied in.
COPY . .
COPY --from=assets /app/public/build ./public/build

# 🛑 The package manifests are written here because the root filesystem is
# read-only where this runs. Discovery boots the application, which refuses to
# boot without the origins (§8.1.4) and, in production, without saying what
# isolates a build (§8.5.11). So this one command gets the example's loopback
# names and builds switched off. Nothing of them is kept: no configuration is
# cached, because configuration is the environment's.
#
# The last line is for a tree whose files anybody may write, which is what a
# checkout on Windows or under a loose umask copies in as.
RUN composer dump-autoload --no-dev --optimize --no-scripts \
    && DOCUP_APP_HOST=docup.localhost \
       DOCUP_DOCS_APEX=docup-docs.localhost \
       DOCUP_PREVIEW_APEX=docup-previews.localhost \
       DOCUP_ASSET_HOST=assets.docup-docs.localhost \
       DOCUP_BUILDS_ENABLED=false \
       php artisan package:discover --ansi \
    && test -s bootstrap/cache/packages.php \
    && test -s bootstrap/cache/services.php \
    && test -s public/build/manifest.json \
    && test ! -e .env \
    && chmod -R go-w /app

# ---------------------------------------------------------------------------
# `runner`: the build runner (SPEC 8.5.13, SPEC 11.2's "runner" trust zone).
#
# 🛑 DocUp's own code plus a Docker client. The runner renders the fixed argv
# template and parses the typed run specification, so it has the application's
# implementation of both rather than a similar one. What makes it a different
# trust zone is that nothing of it is shared: its code is its own image's,
# read-only, so a process that can write in the application's containers
# cannot change what runs beside the socket (RM-29). compose.yaml gives it no
# DB_* variable and no APP_KEY.
#
# 🛑 The client is here and NOT in the application image, deliberately.
# SPEC 8.5.13: "No request-handling or queue-worker process MUST hold a
# container-runtime socket." Keeping the client out of the app image means a
# request-handling process could not use the socket even if one were mounted
# into it by mistake - defence that survives a compose edit.
#
# 🛑 Root, and it stays root (SPEC §19, decision 48). The socket belongs to
# root and reaching it is root on the host whatever this container's user, so
# another user would change the label and not the power. It also gives each
# build its workspace by `chown` to the sandbox's user, which needs a
# capability Docker grants only to root. compose.yaml takes away the rest: a
# read-only root filesystem and three capabilities.
# ---------------------------------------------------------------------------
FROM base AS runner

COPY --from=docker-client /usr/bin/docker /usr/local/bin/docker
COPY --from=code /app /app

# 🛑 Asserted rather than assumed: an image that cannot reach the client it
# exists to run is a container that starts cleanly and fails on its first job.
# Neither half depends on where the image is built: the client prints its
# version without a daemon, and no socket exists while an image builds.
RUN docker --version && test ! -S /var/run/docker.sock

# As 0:0, because hadolint's DL3066 asks for a number an orchestrator can read
# without the image's /etc/passwd.
USER 0:0

CMD ["php", "artisan", "docup:runner"]

# ---------------------------------------------------------------------------
# `app`: the application, the worker and the scheduler. The LAST stage, so a
# build that names no target makes the hardened image.
#
# 🛑 The code belongs to root and the process is www-data, so nothing that
# serves a request can rewrite what it runs (RM-29, CWE-732). compose.yaml
# mounts the root filesystem read-only as well. What is written goes to the
# volumes: `storage`, the artifacts, the spool, and Caddy's two directories.
# ---------------------------------------------------------------------------
FROM base AS app

COPY --from=code /app /app
COPY deploy/Caddyfile /etc/frankenphp/Caddyfile

RUN chown -R www-data:www-data storage \
    && test ! -e /usr/local/bin/docker \
    && test ! -e /usr/local/bin/composer

# www-data, as numbers for the reason the runner gives.
USER 33:33
