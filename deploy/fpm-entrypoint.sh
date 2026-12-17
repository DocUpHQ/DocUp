#!/bin/sh
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
#
# Make the bind-mounted tree writable by www-data, or refuse to start.
#
# 🛑 The image runs as www-data, and the source tree is bind-mounted from the
# host, so the writable directories arrive owned by whoever owns the checkout —
# root on a Docker Desktop 9p mount, the runner's uid in CI. Neither is
# www-data.
#
# Started as root, which is what compose.nginx.yaml's `prepare` service does,
# this hands the directories over. Started as www-data, it can only check them.
# It is fixed at start rather than at build time because the mount replaces
# whatever the image did to /app.
#
# The symptom is worth naming, because it is not where anyone would look: the
# first request 500s with `UnexpectedValueException` from Monolog's
# StreamHandler saying laravel.log "could not be opened in append mode". That
# reads as a logging misconfiguration and is really mount ownership — nothing in
# the message mentions the mount, the uid, or the SAPI.

set -eu

# The two trees Laravel writes, and only those: a `chown -R` across the whole
# mount is slow over 9p and would rewrite the ownership of the developer's own
# checkout on the host.
#
# 🛑 `storage` whole, not a list of its subdirectories. The first version of
# this enumerated storage/{app,framework/*,logs} and got a SECOND 500 from
# Inertia DevTools creating storage/inertia-devtools — a directory no list would
# have predicted, because any package may write under storage and several do.
# The writable unit here is the tree, and naming its members just moves the
# failure to whichever member gets added next.
if [ "$(id -u)" = 0 ]; then
    for dir in storage bootstrap/cache; do
        mkdir -p "/app/${dir}"
        chown -R www-data:www-data "/app/${dir}" 2>/dev/null || true
    done

    # What commands stored here while this image still ran them as root: until
    # it is handed over, a build cannot be published beside it (RM-295). Only
    # what is not already www-data's, so a large store costs a listing.
    find /var/lib/docup/artifacts ! -user www-data -exec chown www-data:www-data {} + 2>/dev/null || true
fi

# 🛑 Verified, not assumed. A chown that failed silently reappears later as the
# Monolog 500 above, and the whole value of doing this here is that the failure
# names the real cause at start-up instead of on the first request.
writable='test -w /app/storage/logs && test -w /app/bootstrap/cache && test -w /var/lib/docup/artifacts'

if [ "$(id -u)" = 0 ]; then
    su -s /bin/sh www-data -c "$writable" || writable=false
fi

if ! sh -c "$writable"; then
    echo "docup: /app/storage, /app/bootstrap/cache or /var/lib/docup/artifacts is not writable by www-data." >&2
    echo "docup: run the 'prepare' service in compose.nginx.yaml, which hands it over." >&2
    echo "docup: php-fpm would 500 on its first log write. Refusing to start." >&2
    exit 1
fi

exec "$@"
