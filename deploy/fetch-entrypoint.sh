#!/bin/sh
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
#
# The SPEC 8.5.7 fetcher.
#
#   "`fetch` MUST run in a DocUp-authored image containing no repository code,
#    with credentials supplied only through a git credential helper reading a
#    file descriptor - never argv, never the remote URL, never the environment.
#    All user-defined hooks including `post_checkout` MUST run in the build
#    sandbox, never the fetcher."
#
# 🛑 The credential arrives on STDIN and nowhere else. That is the whole point
# of this file, and each of the three channels the specification forbids is
# forbidden for a reason an operator can check:
#
#   argv         /proc/<pid>/cmdline is world-readable on the host
#   environment  `docker inspect` returns Config.Env to anyone with the socket
#   the URL      every proxy, every `git remote -v`, every error message
#
# Stdin is none of those. It is written by the runner, read once here, and
# placed on a tmpfs that exits with the container.
#
# 🛑 This script runs NO repository code. It clones and it stops. post_checkout
# and every other hook run in the build sandbox, which has no credential -
# Read the Docs runs post_checkout here instead, and SPEC 8.5.7 says plainly
# that doing so "voids the entire credential separation".
#
# ---------------------------------------------------------------------------
# THREE MODES, and SPEC 8.4.11 is why there is more than one.
#
#   full      clone and check out, in one pass: what a build with no
#             configuration file needs.
#   probe     clone with NO WORKING TREE, then read the four SPEC 8.4.1
#             candidate files and the file list straight out of the object
#             store. Cheap: `--filter=blob:none` means the blobs are not
#             fetched, so this costs the commit and the trees.
#   checkout  check out the clone `probe` left behind, applying the sparse
#             patterns the worker passed after parsing the configuration.
#
# 🛑 The split exists because SPEC 8.4.9 requires configuration to be parsed
# "outside any sandbox", which means in the worker - and SPEC 8.4.11's
# `sparse` key, which decides WHAT to check out, is inside the file being
# checked out. Probing first is the only ordering in which a declarative
# sparse key can take effect on the build that declares it, and it costs one
# extra container start rather than a second clone.

set -eu

MODE="${5:-full}"

# Every value the result file carries is either one of these tokens or
# something git computed. The file list below is the one exception, and it
# is made safe there (RM-97).
case "$MODE" in
    full|probe|checkout) ;;
    *)
        echo "docup-fetch: unknown pass '${MODE}'" >&2
        exit 2
        ;;
esac

CLONE_URL="${1:?clone url}"
REF="${2:?ref}"
TARGET="${3:?target directory}"
# SPEC 8.4.1: configuration discovery runs relative to the component's
# source_path, not to the repository root. Empty means the root.
SOURCE_PATH="${4:-}"

echo "docup-fetch: pass=${MODE} ref=${REF}" >&2

CRED_FILE=/run/cred
RESULT=/workspace/fetch-result.json
SPARSE_FILE=/tmp/docup-sparse

# SPEC 8.4.9's ceiling, applied to a candidate before anything reads it.
MAX_CONFIG_BYTES=262144

# SPEC 8.4.11's patterns, from the 6th argument onwards. Present only in
# `checkout` mode, and only when the configuration declared them.
#
# 🛑 Saved to a file BEFORE the git flags are built. The flags are assembled
# with `set --`, which replaces the positional parameters - so reading the
# patterns afterwards would read the flags instead, apply nothing, and
# (because SPEC 8.4.11 forbids a silent fall back) fail every sparse build
# with a message about sparse not narrowing anything.
: > "$SPARSE_FILE"

if [ "$#" -gt 5 ]; then
    shift 5

    for pattern in "$@"; do
        printf '%s\n' "$pattern" >> "$SPARSE_FILE"
    done
fi

# One read, always, in every mode. The runner always opens stdin for this
# stage and always writes something - the credential, or nothing at all for a
# public repository - then closes. A conditional read would block for ever the
# first time somebody forgot the close.
#
# 🛑 `checkout` needs the credential as much as `probe` does: the clone is
# `--filter=blob:none`, so materialising the working tree fetches blobs from
# the promisor remote, and on a private repository that is an authenticated
# request.
cat > "$CRED_FILE" 2>/dev/null || : > "$CRED_FILE"
chmod 600 "$CRED_FILE"

# SPEC 8.3.4's git safety, restated here rather than inherited: this container
# has no global or system git configuration, and these flags are the only
# thing standing between a hostile URL and git's remote-helper machinery.
# `App\Source\GitSafety` produces the same set for the application side; the
# two are asserted equal by
# GitSafetyTest::test_the_fetcher_enforces_the_same_configuration, because a
# divergence would
# mean the policy the application validates against is not the policy the
# fetcher enforces.
set -- \
    -c protocol.allow=never \
    -c protocol.https.allow=always \
    -c protocol.ssh.allow=never \
    -c protocol.file.allow=never \
    -c protocol.ext.allow=never \
    -c protocol.git.allow=never \
    -c protocol.http.allow=never \
    -c http.followRedirects=false \
    -c submodule.recurse=false \
    -c fetch.recurseSubmodules=false \
    -c core.hooksPath=/dev/null \
    -c core.symlinks=false \
    -c transfer.fsckObjects=true \
    -c fetch.fsckObjects=true \
    -c gc.auto=0 \
    -c core.askPass=

if [ -s "$CRED_FILE" ]; then
    # The helper reads a file on tmpfs. git opens it with a file descriptor,
    # which is what SPEC 8.5.7 asks for; the value is never an argument to
    # anything and never enters this shell's environment.
    #
    # 🛑 And only for the repository's own host (RM-583). A submodule names
    # its own address, and a helper for every host would hand the
    # repository's credential to whichever host a .gitmodules file names.
    CRED_ORIGIN=$(printf '%s' "$CLONE_URL" | sed -n 's#^\(https://[^/@]*\)/.*#\1#p')

    if [ -z "$CRED_ORIGIN" ]; then
        echo "docup-fetch: a credential needs an https address" >&2
        exit 2
    fi

    set -- "$@" -c credential.helper= -c "credential.${CRED_ORIGIN}.helper=!cat $CRED_FILE"
else
    # No credential: make sure git cannot fall back to asking anybody.
    set -- "$@" -c credential.helper=
fi

export GIT_TERMINAL_PROMPT=0
export GIT_ASKPASS=
export GIT_CONFIG_GLOBAL=/dev/null
export GIT_CONFIG_SYSTEM=/dev/null
export GIT_ALLOW_PROTOCOL=https
export GIT_PROTOCOL_FROM_USER=0

# The path prefix inside the tree, for `git show <ref>:<path>`. Empty at the
# repository root, where a leading slash would make git refuse the pathspec.
tree_prefix() {
    if [ -n "$SOURCE_PATH" ]; then
        printf '%s/' "$SOURCE_PATH"
    fi
}

# ---------------------------------------------------------------------------
# probe and full: the clone
# ---------------------------------------------------------------------------
if [ "$MODE" = "full" ] || [ "$MODE" = "probe" ]; then
    mkdir -p "$TARGET"
fi

# 🛑 A full ref, such as a pull request's `refs/pull/7/head` or a merge
# request's `refs/merge-requests/7/head` (RM-409). A pull request from a fork
# has its branch in the fork, so the base repository holds its commit only
# under that ref, and `clone --branch` takes a branch or tag name and nothing
# else. So the clone is made the long way: an empty repository, configured as
# `clone --filter=blob:none` would configure it, and one fetch of that ref.
# Still credential-free and through the same safety flags (SPEC 8.20.2).
# `check-ref-format` first: the value becomes a refspec, and nothing that is
# not a well-formed ref may reach one.
if { [ "$MODE" = "full" ] || [ "$MODE" = "probe" ]; } && [ "${REF#refs/}" != "$REF" ]; then
    if ! git check-ref-format "$REF"; then
        echo "docup-fetch: '${REF}' is not a ref" >&2
        exit 2
    fi

    git init --quiet --initial-branch=docup-head "$TARGET"
    git -C "$TARGET" config core.repositoryformatversion 1
    git -C "$TARGET" config extensions.partialclone origin
    git -C "$TARGET" remote add origin "$CLONE_URL"
    git -C "$TARGET" config remote.origin.promisor true
    git -C "$TARGET" config remote.origin.partialclonefilter blob:none
    git "$@" -C "$TARGET" fetch \
        --quiet \
        --depth=1 \
        --filter=blob:none \
        --no-tags \
        origin "+${REF}:refs/remotes/origin/docup-head"

    # HEAD is the unborn `docup-head`, and fetch refuses to write the branch
    # HEAD names, so the ref lands beside it and the branch is pointed at it.
    git -C "$TARGET" update-ref refs/heads/docup-head refs/remotes/origin/docup-head

    # `full` checks out at once, as `clone` would have; `probe` leaves the
    # working tree empty, and `checkout` fills it later, from HEAD.
    if [ "$MODE" = "full" ]; then
        git "$@" -C "$TARGET" reset --hard --quiet HEAD
    fi
elif [ "$MODE" = "full" ] || [ "$MODE" = "probe" ]; then
    # ADR 0010: `--depth=1 --single-branch` is what makes this cheap; the
    # filter is near-free and becomes load-bearing the moment depth is lifted.
    # Measured on all five providers, none of which silently ignored it.
    if [ "$MODE" = "probe" ]; then
        # 🛑 No working tree at all. The point of the probe is to read four
        # small files out of the object store before deciding which of the
        # other ten thousand to materialise (SPEC 8.4.11).
        git "$@" clone \
            --depth=1 \
            --single-branch \
            --branch "$REF" \
            --filter=blob:none \
            --no-tags \
            --no-checkout \
            --sparse \
            "$CLONE_URL" "$TARGET"
    else
        git "$@" clone \
            --depth=1 \
            --single-branch \
            --branch "$REF" \
            --filter=blob:none \
            --no-tags \
            "$CLONE_URL" "$TARGET"
    fi
fi

# ---------------------------------------------------------------------------
# checkout: materialise the tree the worker asked for
# ---------------------------------------------------------------------------
SPARSE_REQUESTED=false
SPARSE_APPLIED=false

if [ "$MODE" = "checkout" ]; then
    if [ -s "$SPARSE_FILE" ]; then
        SPARSE_REQUESTED=true

        # Cone mode: directory prefixes, which is what a monorepo narrowing
        # actually wants and what git can satisfy without evaluating a
        # pattern against every path in the index. `--stdin` rather than argv
        # because the patterns are repository-supplied and a pattern
        # beginning with a dash would otherwise be read as an option.
        git -C "$TARGET" sparse-checkout set --cone --stdin < "$SPARSE_FILE"
    else
        # 🛑 DISABLED, not left alone. The probe clones with `--sparse`,
        # which initialises a cone containing ONLY the repository root - so a
        # build that declared no `sparse` key would otherwise check out the
        # top-level files and nothing else. Measured: every sub-path
        # component then builds against an empty worktree and fails on a
        # missing configuration file, which reads exactly like the author's
        # mistake.
        git -C "$TARGET" sparse-checkout disable
    fi

    # 🛑 `reset --hard`, not `checkout "$REF"`. After `clone --no-checkout`
    # HEAD is ALREADY on the requested branch, so `git checkout master`
    # reports "Already on 'master'" and populates nothing - the build stage
    # then sees an empty worktree and the generator fails on a missing
    # configuration file, which looks exactly like an author's mistake.
    # `reset --hard` writes the index and the worktree from HEAD, honours the
    # sparse patterns set above, and fetches the missing blobs from the
    # promisor remote.
    git "$@" -C "$TARGET" reset --hard --quiet HEAD

    if [ "$SPARSE_REQUESTED" = "true" ]; then
        # 🛑 SPEC 8.4.11: "MUST fail loudly rather than silently falling back
        # to a full clone." git reports `core.sparseCheckout` and the skipped
        # entries, and BOTH are checked: the setting can be true while every
        # entry is still materialised, which is the exact silent failure the
        # requirement is about.
        if [ "$(git -C "$TARGET" config --get core.sparseCheckout 2>/dev/null || echo false)" = "true" ]; then
            # `S` marks an index entry git deliberately did NOT materialise.
            # One of those is the proof that the narrowing took effect.
            SKIPPED=$(git -C "$TARGET" ls-files -t | grep -c '^S ' || true)

            if [ "${SKIPPED:-0}" -gt 0 ]; then
                SPARSE_APPLIED=true
            fi
        fi

        if [ "$SPARSE_APPLIED" != "true" ]; then
            echo "docup-fetch: sparse checkout was requested and narrowed nothing" >&2
            exit 64
        fi

        # 🛑 ...and every requested path produced something.
        #
        # Cone mode ALWAYS materialises the repository root, so a mistyped
        # pattern narrows perfectly and leaves a worktree with the top-level
        # files and nothing else - which passes the check above and is not
        # what the author asked for. The build would then fail on a missing
        # configuration file, which reads as their mistake rather than as
        # their typo three lines up. Measured, not supposed.
        while IFS= read -r pattern; do
            [ -n "$pattern" ] || continue

            if [ ! -e "$TARGET/$pattern" ]; then
                echo "docup-fetch: sparse path '$pattern' does not exist at this commit" >&2
                exit 64
            fi
        done < "$SPARSE_FILE"
    fi
fi

# ---------------------------------------------------------------------------
# SPEC 8.3.5: submodules, one level deep, on the repository's opt-in (RM-583)
# ---------------------------------------------------------------------------
# DOCUP_SUBMODULES is `all` or one path a line, and DOCUP_SUBMODULES_EXCLUDE
# one path a line; the worker sets them only for a repository that opted in.
# The paths come from .gitmodules, which the repository wrote, so one that
# starts with a dash or a slash or holds `..` is skipped, and each reaches git
# after `--`. No `--recursive`: submodule.recurse=false above keeps it so.
SUBMODULES_FETCHED=0

if [ "$MODE" != "probe" ] && [ -n "${DOCUP_SUBMODULES:-}" ] && [ -f "$TARGET/.gitmodules" ]; then
    git -C "$TARGET" config -f .gitmodules --get-regexp '^submodule\..*\.path$' 2>/dev/null \
        | cut -d' ' -f2- > /tmp/docup-submodules || :

    while IFS= read -r path; do
        case "$path" in
            ''|-*|/*|*..*) continue ;;
        esac

        if [ "$DOCUP_SUBMODULES" != "all" ] && ! printf '%s\n' "$DOCUP_SUBMODULES" | grep -qxF -e "$path"; then
            continue
        fi

        if [ -n "${DOCUP_SUBMODULES_EXCLUDE:-}" ] && printf '%s\n' "$DOCUP_SUBMODULES_EXCLUDE" | grep -qxF -e "$path"; then
            continue
        fi

        git "$@" -C "$TARGET" submodule update --init --depth 1 --no-recommend-shallow --quiet -- "$path" </dev/null
        SUBMODULES_FETCHED=$((SUBMODULES_FETCHED + 1))
    done < /tmp/docup-submodules

    rm -f /tmp/docup-submodules
fi

# ---------------------------------------------------------------------------
# the facts
# ---------------------------------------------------------------------------

# ADR 0010 / SPEC 18.14: the "filter honoured" flag. The failure this records
# is SILENT - a server without partial-clone support completes the clone
# perfectly and says nothing - so the evidence has to be read out of the
# clone's own configuration and carried back.
PROMISOR=$(git -C "$TARGET" config --get remote.origin.promisor 2>/dev/null || echo false)
FILTER=$(git -C "$TARGET" config --get remote.origin.partialclonefilter 2>/dev/null || echo "")
SHALLOW=$(git -C "$TARGET" rev-parse --is-shallow-repository)
SHA=$(git -C "$TARGET" rev-parse HEAD)
FILES=$(git -C "$TARGET" ls-files | wc -l | tr -d ' ')
BYTES=$(du -sb "$TARGET/.git" 2>/dev/null | cut -f1 || echo 0)

# SPEC 8.4.1's discovery order, relative to source_path, read from the OBJECT
# STORE rather than from a working tree - `probe` has no working tree, and
# reading the same way in every mode means the four candidates are found at
# the same point in the same order whichever mode ran.
#
# 🛑 Named and digested here; NOT parsed. SPEC 8.4.9 requires configuration to
# be parsed "outside any sandbox under hard caps", and this container is the
# one place a repository's bytes and a credential have been in the same
# process. The worker decides what the contents mean.
PREFIX=$(tree_prefix)
CONFIG_FILE=""
CONFIG_B64=""
CONFIG_OVERSIZE=false

# RM-721: whether a candidate exists is read from the tree, which a blobless
# clone holds, so it needs no fetch. Its bytes may not be here yet, and git
# fetches them from the repository then, so those reads carry the login
# ("$@"). Without it a private repository's configuration read as "none":
# its `sparse` key and everything else were silently ignored. A file that
# exists and cannot be read now stops the fetch, never reads as absent.
for candidate in .docup.yaml .docup.yml .readthedocs.yaml .readthedocs.yml; do
    if [ -n "$(git -C "$TARGET" ls-tree --name-only HEAD -- "${PREFIX}${candidate}" 2>/dev/null)" ]; then
        CONFIG_FILE="$candidate"
        break
    fi
done

if [ -n "$CONFIG_FILE" ]; then
    CONFIG_BYTES=$(git "$@" -C "$TARGET" cat-file -s "HEAD:${PREFIX}${CONFIG_FILE}")

    if [ "$CONFIG_BYTES" -gt "$MAX_CONFIG_BYTES" ]; then
        # SPEC 8.4.9's 256 KiB ceiling, applied before the bytes are read into
        # anything. The worker turns this into `config.too_large`.
        CONFIG_OVERSIZE=true
        CONFIG_DIGEST="oversize"
    else
        git "$@" -C "$TARGET" cat-file blob "HEAD:${PREFIX}${CONFIG_FILE}" > /tmp/docup-config
        CONFIG_DIGEST=$(sha256sum /tmp/docup-config | cut -d' ' -f1)
        CONFIG_B64=$(base64 -w0 < /tmp/docup-config)
        rm -f /tmp/docup-config
    fi
else
    CONFIG_DIGEST=$(printf '' | sha256sum | cut -d' ' -f1)
fi

# The shallow file list a toolchain preset detects on and resolves its
# generator configuration from (SPEC 11.4). Three levels deep and 400 entries,
# because the deepest thing any shipped preset looks for is
# `docs/.vitepress/config.ts` - an unbounded listing of a monorepo would be
# megabytes of JSON for an answer that is four paths long.
#
# 🛑 RM-97 (S2-07): this list is written into JSON by hand, so it must hold
# nothing that needs escaping. With core.quotePath on, git C-quotes every
# name containing a byte outside printable ASCII, a double quote or a
# backslash, and only those, so a quoted name starts with a double quote.
# Those names are dropped. One "docs/caf\303\251.md" escape used to make
# the whole file invalid JSON. The runner then read no facts at all, which
# silently skipped §8.5.1's pin check and the author's configuration file.
# Nothing a preset detects on has such a name, and a name that is not
# listed here is still checked out. quotePath is set explicitly, so the
# guarantee does not depend on the git configuration this runs under.
# Names over 255 bytes are dropped too, so the result has a size the
# runner can bound (DockerRunnerDriver::MAX_FACTS_BYTES).
# The prefix is stripped as a literal string. It used to be a sed pattern,
# where the root component's "./" matched any one character and a slash,
# so "x/y.md" was listed as "y.md".
FILE_LIST=$(git -c core.quotePath=true -C "$TARGET" ls-tree -r --name-only HEAD -- "${PREFIX}" 2>/dev/null \
    | grep -v '^"' \
    | awk -v p="$PREFIX" 'index($0, p) == 1 { $0 = substr($0, length(p) + 1) } { print }' \
    | awk -F/ 'NF <= 3 && length($0) <= 255' \
    | head -n 400 \
    | awk '{ printf "%s\"%s\"", (NR>1 ? "," : ""), $0 }')

cat > "$RESULT" <<JSON
{
  "mode": "$MODE",
  "commit_sha": "$SHA",
  "filter_honoured": $( [ "$PROMISOR" = "true" ] && echo true || echo false ),
  "partial_clone_filter": "$FILTER",
  "shallow": $SHALLOW,
  "worktree_files": $FILES,
  "fetched_bytes": $BYTES,
  "sparse_requested": $SPARSE_REQUESTED,
  "sparse_applied": $SPARSE_APPLIED,
  "submodules_fetched": $SUBMODULES_FETCHED,
  "config_found": $( [ -n "$CONFIG_FILE" ] && echo true || echo false ),
  "config_file": "$CONFIG_FILE",
  "config_oversize": $CONFIG_OVERSIZE,
  "config_digest": "$CONFIG_DIGEST",
  "config_b64": "$CONFIG_B64",
  "files": [$FILE_LIST]
}
JSON

# 🛑 The clone's own git metadata is removed before the build stage mounts the
# volume. A `.git` directory in the build sandbox is a credential cache
# waiting to be written to, a remote URL to exfiltrate to, and a way for
# repository code to learn things about the fetch it has no business knowing.
#
# Kept in `probe` mode, which is not an exception to that: the probe has no
# working tree for a build to be started from, and the `checkout` pass that
# follows removes it here before anything mounts the workspace.
if [ "$MODE" != "probe" ]; then
    rm -rf "$TARGET/.git"

    # A submodule's own `.git` is a file naming the directory just removed:
    # nothing a build can use, and nothing it should see (RM-583).
    find "$TARGET" -name .git -prune -exec rm -rf {} + 2>/dev/null || :
fi

rm -f "$CRED_FILE" "$SPARSE_FILE"
