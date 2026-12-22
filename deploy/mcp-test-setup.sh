#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
#
# Certificates for the MCP conformance rig (compose.mcp.yaml). For tests only.
#
#   bash deploy/mcp-test-setup.sh   # makes a CA and a certificate for the two hosts
#
# deploy/verify-mcp.sh runs it, then has the application's container trust the
# CA the way an operator's own would, so the outbound client that fetches the
# AI application's document keeps verifying certificates.
#
# 🛑 The CA's key is used once and deleted: a CA that signs nothing more is one
# nobody can use. .gitignore keeps the directory out of the repository.

set -euo pipefail
cd "$(dirname "$0")/.."

DIR=deploy/mcp-tls
mkdir -p "$DIR"

if [[ -f "$DIR/ca.crt" ]] && [[ -f "$DIR/edge.key" ]] \
  && openssl x509 -in "$DIR/edge.crt" -noout -checkend 86400 >/dev/null 2>&1; then
  echo 'mcp-setup: the certificate is present and valid'
  exit 0
fi

# Git Bash rewrites `/CN=…` as a path without this; Linux ignores it.
export MSYS_NO_PATHCONV=1

openssl req -x509 -newkey rsa:2048 -nodes -days 30 \
  -keyout "$DIR/ca.key" -out "$DIR/ca.crt" -subj '/CN=DocUp MCP conformance CA' \
  -addext 'basicConstraints=critical,CA:TRUE' -addext 'keyUsage=critical,keyCertSign' 2>/dev/null
openssl req -newkey rsa:2048 -nodes \
  -keyout "$DIR/edge.key" -out "$DIR/edge.csr" -subj '/CN=docup.test' 2>/dev/null
printf 'subjectAltName=DNS:docup.test,DNS:agent.mcp-client.test\nextendedKeyUsage=serverAuth\n' > "$DIR/edge.ext"
openssl x509 -req -days 30 -in "$DIR/edge.csr" -CA "$DIR/ca.crt" -CAkey "$DIR/ca.key" -CAcreateserial \
  -extfile "$DIR/edge.ext" -out "$DIR/edge.crt" 2>/dev/null

rm -f "$DIR/ca.key" "$DIR/ca.srl" "$DIR/edge.csr" "$DIR/edge.ext"
chmod 0644 "$DIR/edge.key" "$DIR/edge.crt" "$DIR/ca.crt"
echo 'mcp-setup: made a certificate for docup.test and agent.mcp-client.test (30 days)'
