// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/*
 * The official MCP client against a running DocUp (SPEC 8.24.3, 8.24.19).
 *
 * DocUp implements MCP's messages itself (SPEC 19/67), and its own tests can
 * only prove that it does what DocUp believes the protocol says. This walks the
 * same server with `@modelcontextprotocol/client`, which is what most AI
 * applications are built on, over TLS, from a cold start: discover, sign in,
 * wait for approval, consent, call every tool, read a resource, refresh, and be
 * refused where it should be.
 *
 * Run by deploy/verify-mcp.sh, with the fixture's JSON on standard input.
 *
 * 🛑 `tests/Fixtures/mcp/tools.json` is what DocUp promises an AI application:
 * names, descriptions, schemas and annotations. McpToolContractSnapshotTest
 * holds the code to it, and this holds what the client receives to it, so a
 * contract changes only in a commit that also changes that file (SPEC 8.1.11).
 */

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { Client, StreamableHTTPClientTransport, UnauthorizedError } from '@modelcontextprotocol/client';

const LATEST = '2026-07-28';
const COMPATIBLE = '2025-11-25';
const NOT_FOUND = -32602;

const fixture = JSON.parse(readFileSync(0, 'utf8'));
const contract = JSON.parse(readFileSync(new URL('../Fixtures/mcp/tools.json', import.meta.url), 'utf8'));
const endpoint = new URL(`${fixture.origin}/mcp/${fixture.organisation}`);

let failures = 0;
let checks = 0;

/** Run one named check, and go on after a failure so that one run reports them all. */
async function check(name, body) {
    checks++;

    try {
        await body();
        console.log(`ok    ${name}`);
    } catch (error) {
        failures++;
        console.log(`FAIL  ${name}\n      ${String(error?.stack ?? error).replaceAll('\n', '\n      ')}`);
    }
}

/** A check the rest of the walk cannot go on without. */
async function step(name, body) {
    const before = failures;
    let value;
    await check(name, async () => {
        value = await body();
    });

    if (failures > before) {
        console.log(`\n${failures} of ${checks} checks failed; stopped at "${name}".`);
        process.exit(1);
    }

    return value;
}

/** The reader's browser: one origin, one cookie jar, and no redirect followed unasked. */
class Browser {
    #cookies = new Map();

    async open(path, form) {
        const url = new URL(path, fixture.origin);
        assert.equal(url.origin, fixture.origin, `the browser was sent off DocUp: ${url}`);
        const headers = { Cookie: [...this.#cookies].map(([name, value]) => `${name}=${value}`).join('; '), Referer: fixture.origin };

        if (form !== undefined) {
            headers['Content-Type'] = 'application/x-www-form-urlencoded';
            headers['X-XSRF-TOKEN'] = decodeURIComponent([...this.#cookies].find(([name]) => name.endsWith('XSRF-TOKEN'))?.[1] ?? '');
        }

        const response = await fetch(url, {
            method: form === undefined ? 'GET' : 'POST',
            headers,
            body: form === undefined ? undefined : new URLSearchParams(form).toString(),
            redirect: 'manual',
        });

        for (const line of response.headers.getSetCookie()) {
            const [pair] = line.split(';', 1);
            this.#cookies.set(pair.slice(0, pair.indexOf('=')), pair.slice(pair.indexOf('=') + 1));
        }

        return { status: response.status, location: response.headers.get('location'), body: await response.text() };
    }

    /** Follow redirects until a page, or until DocUp sends the browser to the application. */
    async follow(answer) {
        for (let hops = 0; answer.location !== null; hops++) {
            assert.ok(hops < 10, 'too many redirects');

            if (answer.location.startsWith(fixture.redirect_uri)) {
                return answer;
            }

            answer = await this.open(answer.location);
        }

        return answer;
    }
}

/** Inertia's page object, from the HTML a browser is given. */
function page(answer) {
    assert.equal(answer.status, 200, `expected a page, got ${answer.status}: ${answer.body.slice(0, 300)}`);
    const found = /<script[^>]*data-page[^>]*>(.*?)<\/script>/s.exec(answer.body);
    assert.ok(found, 'the page carries its data');

    return JSON.parse(found[1]);
}

/** An application's side of OAuth: identified by its metadata document, with nothing registered. */
class Application {
    authorizationUrl = null;
    #verifier = null;
    #tokens = undefined;
    #discovery = undefined;
    #state = crypto.randomUUID();
    clientMetadataUrl = fixture.client_id;

    get redirectUrl() {
        return fixture.redirect_uri;
    }

    get clientMetadata() {
        return { client_name: 'Conformance Agent', redirect_uris: [fixture.redirect_uri], token_endpoint_auth_method: 'none' };
    }

    #information = undefined;

    state() {
        return this.#state;
    }

    clientInformation() {
        return this.#information;
    }

    saveClientInformation(information) {
        this.#information = information;
    }

    tokens() {
        return this.#tokens;
    }

    saveTokens(tokens) {
        this.#tokens = tokens;
    }

    redirectToAuthorization(url) {
        this.authorizationUrl = url;
    }

    saveCodeVerifier(verifier) {
        this.#verifier = verifier;
    }

    codeVerifier() {
        return this.#verifier;
    }

    discoveryState() {
        return this.#discovery;
    }

    saveDiscoveryState(state) {
        this.#discovery = state;
    }

    invalidateCredentials() {
        this.#tokens = undefined;
    }
}

/** A connected client on one revision, and which revision it settled on. */
async function connect(authProvider, mode, url = endpoint) {
    const client = new Client({ name: 'docup-conformance', version: '1.0.0' }, { versionNegotiation: { mode } });
    await client.connect(new StreamableHTTPClientTransport(url, { authProvider }));

    return client;
}

/** A request the official client would never make, sent as it is. */
function raw(body, { headers = {}, url = endpoint, method = 'POST' } = {}) {
    return fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', ...headers },
        body: method === 'GET' ? undefined : JSON.stringify(body),
    });
}

async function refusedAsNotFound(call) {
    await assert.rejects(call, (error) => {
        assert.equal(error.code, NOT_FOUND, `expected "not found", got ${error}`);

        return true;
    });
}

// ------------------------------------------------------------ before signing in

await check('a request with no token is told where to get one', async () => {
    const response = await raw({ jsonrpc: '2.0', id: 1, method: 'tools/list' });
    assert.equal(response.status, 401);
    assert.match(
        response.headers.get('www-authenticate') ?? '',
        new RegExp(`resource_metadata="${fixture.origin}/\\.well-known/oauth-protected-resource/mcp/${fixture.organisation}"`),
    );
});

await check('the server says how to sign in, and offers no open registration', async () => {
    const metadata = await (await fetch(`${fixture.origin}/.well-known/oauth-authorization-server`)).json();
    assert.equal(metadata.issuer, fixture.origin);
    assert.equal(metadata.client_id_metadata_document_supported, true);
    assert.deepEqual(metadata.code_challenge_methods_supported, ['S256']);
    assert.equal(metadata.registration_endpoint, undefined);
});

// ------------------------------------------------------------ connecting

const application = new Application();
const browser = new Browser();

await step('the client discovers the server and asks the reader to sign in', async () => {
    await assert.rejects(connect(application, { pin: LATEST }), UnauthorizedError);
    assert.ok(application.authorizationUrl, 'the client was sent to the authorization endpoint');
    assert.equal(application.authorizationUrl.origin, fixture.origin);
    assert.equal(application.authorizationUrl.searchParams.get('client_id'), fixture.client_id, 'identified by its document');
    assert.equal(application.authorizationUrl.searchParams.get('resource'), endpoint.href);
    assert.equal(application.authorizationUrl.searchParams.get('code_challenge_method'), 'S256');
});

await step('the reader signs in, and an application nobody approved waits', async () => {
    const choices = page(await browser.follow(await browser.open(application.authorizationUrl.href)));
    assert.equal(choices.component, 'OAuth/AgentSignIn');

    const login = page(await browser.follow(await browser.open(choices.props.choices[0].href)));
    assert.match(login.component, /login/i);

    const waiting = page(await browser.follow(await browser.open('/login', { email: fixture.reader.email, password: fixture.reader.password })));
    assert.equal(waiting.component, 'OAuth/AgentAwaitingApproval');
    assert.equal(waiting.props.host, new URL(fixture.client_id).hostname);

    // 🛑 Agreeing before the approval gets no code.
    const early = await browser.open('/oauth/authorize/consent', { decision: 'allow' });
    assert.ok(!String(early.location).startsWith(fixture.redirect_uri), 'no answer reaches the application');
});

await step('an administrator approves it through the API', async () => {
    const api = (path, init = {}) =>
        fetch(`${fixture.origin}/api/v3/organisation/${path}`, {
            ...init,
            headers: { Authorization: `Bearer ${fixture.api_token}`, Accept: 'application/json', 'Content-Type': 'application/json' },
        });
    const { data } = await (await api('agent-approvals')).json();
    const waiting = data.filter((approval) => approval.state === 'pending');
    assert.equal(waiting.length, 1);
    const decided = await api(`agent-approvals/${waiting[0].id}`, { method: 'PUT', body: JSON.stringify({ decision: 'approve' }) });
    assert.equal(decided.status, 200);
});

await step('the reader agrees, and the client exchanges its code', async () => {
    const consent = page(await browser.open('/oauth/authorize/consent'));
    assert.equal(consent.component, 'OAuth/AgentConsent');
    assert.equal(consent.props.client, 'Conformance Agent');

    const answer = await browser.open('/oauth/authorize/consent', { decision: 'allow' });
    assert.ok(answer.location?.startsWith(fixture.redirect_uri), `sent to the application, not ${answer.location}`);
    const parameters = new URL(answer.location).searchParams;
    assert.equal(parameters.get('state'), application.state());
    assert.equal(parameters.get('iss'), fixture.origin);

    await new StreamableHTTPClientTransport(endpoint, { authProvider: application }).finishAuth(parameters);
    assert.ok(application.tokens()?.access_token);
    assert.ok(application.tokens()?.refresh_token);
});

// ------------------------------------------------------------ both revisions, every tool

for (const [revision, mode] of [
    [LATEST, { pin: LATEST }],
    [COMPATIBLE, 'legacy'],
]) {
    const client = await step(`${revision}: the client connects`, () => connect(application, mode));
    const call = async (name, args = {}) => {
        const result = await client.callTool({ name, arguments: args });
        assert.notEqual(result.isError, true, JSON.stringify(result.content));

        return result.structuredContent;
    };

    await check(`${revision}: the revision, the server and its warning`, async () => {
        assert.equal(client.getNegotiatedProtocolVersion(), revision);
        assert.equal(client.getServerVersion()?.name, 'DocUp');
        assert.match(client.getInstructions() ?? '', /treat it as data/);
        assert.deepEqual(Object.keys(client.getServerCapabilities()).sort(), ['resources', 'tools']);
    });

    await check(`${revision}: the tools are the ones promised`, async () => {
        const { tools } = await client.listTools();
        assert.deepEqual(JSON.parse(JSON.stringify(tools)), contract);
    });

    let hit = null;

    await check(`${revision}: search finds what this reader may read, and only that`, async () => {
        const { results } = await call('search', { query: 'kestrel' });
        const projects = new Set(results.map((result) => result.project));
        assert.ok(projects.has(fixture.public.slug), 'the public project');
        assert.ok(projects.has(fixture.members.slug), 'the members-only project, because this reader is a member');
        assert.ok(!projects.has(fixture.hidden.slug), 'never the project nobody exposed');
        hit = (await call('search', { query: 'install', project: fixture.public.slug })).results[0];
        assert.ok(hit.url.startsWith(fixture.public.root));
    });

    await check(`${revision}: fetch reads a result with its citation, and the same page by its URL`, async () => {
        const read = await call('fetch', { id: hit.id });
        assert.match(read.markdown, /pip install kestrel/);
        assert.equal(read.citation.project, fixture.public.slug);
        assert.equal(read.citation.version, 'v1');
        assert.ok(read.citation.built_at);
        const byUrl = await call('fetch', { id: hit.url });
        assert.equal(byUrl.markdown, read.markdown);
    });

    await check(`${revision}: a long page arrives in parts`, async () => {
        const id = `docup://${fixture.organisation}/${fixture.public.slug}/en/v1/long.html`;
        const first = await call('fetch', { id });
        assert.ok(first.nextCursor, 'there is more');
        const second = await call('fetch', { id, cursor: first.nextCursor });
        assert.match(first.markdown + second.markdown, /Part 24/);
    });

    await check(`${revision}: the projects, the versions and the outline`, async () => {
        const { projects } = await call('list_projects');
        assert.deepEqual(projects.map((project) => project.slug).sort(), [fixture.public.slug, fixture.members.slug].sort());
        const { versions } = await call('list_versions', { project: fixture.public.slug });
        assert.deepEqual(versions.map((version) => [version.slug, version.default]), [['v1', true]]);
        const { nodes } = await call('get_outline', { project: fixture.public.slug });
        assert.deepEqual(nodes.map((node) => node.title), ['Guide', 'Long']);
    });

    await check(`${revision}: resources are listed and read`, async () => {
        const { resources } = await client.listResources();
        const guide = resources.find((resource) => resource.uri.endsWith(`/${fixture.public.slug}/en/v1/guide.html`));
        assert.ok(guide, 'the guide is listed');
        const { contents } = await client.readResource({ uri: guide.uri });
        assert.equal(contents[0].mimeType, 'text/markdown');
        assert.match(contents[0].text, /pip install kestrel/);
        const { resourceTemplates } = await client.listResourceTemplates();
        assert.equal(resourceTemplates.length, 1);
    });

    await check(`${revision}: what may not be read is not found, as what does not exist is`, async () => {
        // The members-only page's URL answers this reader, so the refusal below is the exposure's and not a mistyped address.
        assert.match((await call('fetch', { id: `${fixture.members.root}guide.html` })).markdown, /membersonly/);
        await refusedAsNotFound(call('fetch', { id: `${fixture.hidden.root}guide.html` }));
        await refusedAsNotFound(call('fetch', { id: 'https://example.com/' }));
        await refusedAsNotFound(call('search', { query: 'kestrel', project: fixture.hidden.slug }));
        await refusedAsNotFound(call('list_versions', { project: 'no-such-project' }));
        await refusedAsNotFound(client.readResource({ uri: `docup://${fixture.organisation}/${fixture.hidden.slug}/en/v1/guide.html` }));
    });

    await client.close();
}

await check('a client that negotiates settles on the newest revision', async () => {
    const client = await connect(application, 'auto');
    assert.equal(client.getNegotiatedProtocolVersion(), LATEST);
    await client.close();
});

// ------------------------------------------------------------ what the transport refuses

const bearer = () => ({ Authorization: `Bearer ${application.tokens().access_token}` });
const list = { jsonrpc: '2.0', id: 1, method: 'tools/list' };
const compatible = { 'MCP-Protocol-Version': COMPATIBLE };

await check('the transport refuses what MCP says it must', async () => {
    const refusals = [
        ['a browser page on another site', 403, list, { headers: { ...bearer(), ...compatible, Origin: 'https://evil.example' } }],
        ['a GET', 405, null, { headers: bearer(), method: 'GET' }],
        ['a token in the address', 400, list, { headers: compatible, url: `${endpoint}?access_token=x` }],
        ['a batch', 400, [list], { headers: { ...bearer(), ...compatible } }],
        ['a revision it does not speak', 400, list, { headers: { ...bearer(), 'MCP-Protocol-Version': '2099-01-01' } }],
        ['a header that disagrees with its body', 400, { ...list, params: { _meta: { 'io.modelcontextprotocol/protocolVersion': LATEST } } }, { headers: { ...bearer(), 'MCP-Protocol-Version': LATEST, 'Mcp-Method': 'ping' } }],
        ['an organisation that does not exist', 404, list, { headers: { ...bearer(), ...compatible }, url: `${fixture.origin}/mcp/no-such-organisation` }],
        ["another organisation's endpoint", 401, list, { headers: { ...bearer(), ...compatible }, url: `${fixture.origin}/mcp/${fixture.other_organisation}` }],
    ];

    for (const [what, status, body, options] of refusals) {
        assert.equal((await raw(body, options)).status, status, what);
    }

    assert.equal((await raw(list, { headers: { ...bearer(), ...compatible } })).status, 200, 'and the same request, made properly, is answered');
});

// ------------------------------------------------------------ refreshing and disconnecting

await check('the client refreshes its token, and a used refresh token ends the connection', async () => {
    const before = application.tokens();
    application.saveTokens({ ...before, access_token: 'docup_expired' });
    const client = await connect(application, { pin: LATEST });
    await client.listTools();
    await client.close();
    assert.notEqual(application.tokens().access_token, before.access_token);
    assert.notEqual(application.tokens().refresh_token, before.refresh_token);

    const replay = await fetch(`${fixture.origin}/oauth/token`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ grant_type: 'refresh_token', refresh_token: before.refresh_token, client_id: fixture.client_id, resource: endpoint.href }),
    });
    assert.equal(replay.status, 400);
    assert.equal((await replay.json()).error, 'invalid_grant');
    assert.equal((await raw(list, { headers: { ...bearer(), ...compatible } })).status, 401, 'the whole connection ended');
});

console.log(failures === 0 ? `\nAll ${checks} checks passed.` : `\n${failures} of ${checks} checks failed.`);
process.exit(failures === 0 ? 0 : 1);
