<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Mcp\AgentAccess;
use App\OAuth\ClientIdentifier;
use App\OAuth\MetadataDocuments;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.18: "`docup:doctor` MUST report MCP enabled with anonymous access."
 *
 * Off is a pass: it is the shipped state. On is a pass that says how many
 * organisations let agents in. On with anonymous access is a warning, because
 * it means anybody's agent, with no sign-in at all, can read the public pages
 * of every exposed project, and an operator should have chosen that rather
 * than inherited it.
 */
final class McpCheck implements DoctorCheck
{
    /** How many applications are asked before their silence is this server's. */
    private const int APPLICATIONS = 3;

    public function run(DoctorReport $report): void
    {
        if (! AgentAccess::installationEnabled()) {
            $report->pass('MCP server', 'off (DOCUP_MCP_ENABLED); no AI agent can connect', 'SPEC 8.24.1');

            return;
        }

        $this->authorizationServer($report);
        $this->applicationMetadata($report);

        $open = (int) DB::table('organisations')->whereNull('deleted_at')->where('agent_access', '!=', 'off')->count();
        $summary = 'on; '.$open.' organisation'.($open === 1 ? '' : 's').' let agents in';

        if (AgentAccess::anonymousAllowed()) {
            $report->warn(
                'MCP server',
                $summary.'. Anonymous access is on (DOCUP_MCP_ANONYMOUS): any agent, with no sign-in, can read the public pages of exposed projects.',
                'SPEC 8.24.18',
            );

            return;
        }

        $report->pass('MCP server', $summary, 'SPEC 8.24.1');
    }

    /**
     * §8.24.18: "client-metadata egress that fails".
     *
     * Asked of the applications people here already use, the latest few, and
     * a warning only when none of their documents can be fetched: one that
     * cannot is a site that is down, and all of them is this server's own way
     * out. With no application yet there is nobody to ask, and DocUp contacts
     * no host of its own choosing to find out.
     */
    private function applicationMetadata(DoctorReport $report): void
    {
        $documents = app(MetadataDocuments::class);
        $hosts = [];

        foreach (DB::table('oauth_clients')->where('kind', 'metadata')->orderByDesc('fetched_at')->limit(self::APPLICATIONS)->pluck('client') as $client) {
            if (! is_string($client)) {
                continue;
            }

            if ($documents->reachable($client)) {
                $report->pass('MCP application metadata', 'an application\'s metadata document can be fetched', 'SPEC 8.24.11');

                return;
            }

            $hosts[] = (string) ClientIdentifier::host($client);
        }

        if ($hosts === []) {
            $report->pass('MCP application metadata', 'no application has connected yet, so there is none to fetch', 'SPEC 8.24.11');

            return;
        }

        $report->warn(
            'MCP application metadata',
            'could not fetch any of the last '.count($hosts).' (at '.implode(', ', array_unique($hosts)).'), so nobody can connect an application until this server can reach their hosts over https',
            'SPEC 8.24.18',
        );
    }

    /**
     * §8.24.18: "an issuer that is not `https`, metadata endpoints that fail
     * a self-fetch". Run only while MCP is on, since the metadata is a 404
     * otherwise, and that is correct.
     *
     * 🛑 The fetch is in-process, through the HTTP kernel, not over the
     * network: §8.3.9 sends every outbound request through the one hardened
     * client, which refuses the loopback and private addresses the edge
     * listens on (the containment self-test meets the same rule and leaves
     * its fetch to a deploy script). This proves the route, its middleware
     * and the document. The edge's half is the conformance job's (RM-365).
     */
    private function authorizationServer(DoctorReport $report): void
    {
        $origin = config('docup.origins.app');

        if (! is_string($origin) || trim($origin) === '') {
            $report->fail(
                'MCP authorization server',
                'no dashboard origin (DOCUP_APP_HOST), so the issuer would follow each request\'s Host header and would not be https',
                'SPEC 8.24.10',
            );

            return;
        }

        $issuer = 'https://'.strtolower(trim($origin));
        $response = self::fetch($issuer.'/.well-known/oauth-authorization-server');
        $metadata = json_decode((string) $response->getContent(), true);

        if ($response->getStatusCode() !== 200 || ! is_array($metadata) || ($metadata['issuer'] ?? null) !== $issuer) {
            $report->fail(
                'MCP authorization server',
                'the metadata at '.$issuer.'/.well-known/oauth-authorization-server did not answer with this issuer (HTTP '.$response->getStatusCode().')',
                'SPEC 8.24.18',
            );

            return;
        }

        $report->pass('MCP authorization server', 'issuer '.$issuer.'; metadata answers', 'SPEC 8.24.10');
    }

    /**
     * Answer an address through the HTTP kernel, and leave the request being
     * served as it was.
     *
     * 🛑 The kernel makes the request it handles the application's current
     * one, and the URL generator follows it. The Health page runs these checks
     * while it is being served, so without the second half its own scripts were
     * linked at this address: `https`, and no port. Where the dashboard is on
     * neither, the page was blank.
     */
    private static function fetch(string $url): Response
    {
        $serving = app()->bound('request') ? app('request') : null;

        try {
            return app(Kernel::class)->handle(Request::create($url, 'GET', server: ['HTTPS' => 'on']));
        } finally {
            if ($serving instanceof Request) {
                app()->instance('request', $serving);
                Facade::clearResolvedInstance('request');
            }
        }
    }
}
