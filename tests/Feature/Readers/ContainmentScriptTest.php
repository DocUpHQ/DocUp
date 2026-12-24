<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * 🛑 §8.12.22 (RM-722): `deploy/containment-self-test.sh` itself, run with a
 * stub `curl` and a stub artisan, so the script's own decisions are tested
 * and not only the command it reports to.
 *
 * Behind a proxy that ends TLS, the edge answers the probe's plain request
 * with a redirect to HTTPS before it decides anything about the asset. The
 * script recorded that 308 as a refusal, so the mandatory proof passed while
 * proving nothing; with the edge left on `app`, it could not pass at all.
 */
final class ContainmentScriptTest extends TestCase
{
    private string $bin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bin = sys_get_temp_dir().'/docup-containment-'.bin2hex(random_bytes(4));
        mkdir($this->bin, 0o755, true);

        // A plan naming one private page, and every --record call written down.
        file_put_contents($this->bin.'/artisan', "#!/bin/sh\nif [ \"\$2\" = \"--plan\" ]; then printf 'state=probe\\nhost=docs.example.test\\npath=/en/latest/private.html\\n'; exit 0; fi\necho \"\$@\" >> \"\$(dirname \"\$0\")/recorded\"\nexit 0\n");
        chmod($this->bin.'/artisan', 0o755);
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->bin.'/*') as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->bin);

        parent::tearDown();
    }

    public function test_a_redirect_to_https_at_the_same_address_proves_nothing(): void
    {
        // Every request answers 308 to the same page over HTTPS.
        $this->curl("case \"\$*\" in *redirect_url*) printf 'https://docs.example.test/en/latest/private.html' ;; *) printf '308' ;; esac");

        $run = $this->runScript(['DOCUP_CONTAINMENT_SCHEME' => 'http']);

        $this->assertSame(1, $run->getExitCode(), '🛑 a redirect to HTTPS was recorded as containment: '.$run->getErrorOutput());
        $this->assertStringContainsString('--status=0', (string) @file_get_contents($this->bin.'/recorded'));
        $this->assertStringContainsString('DOCUP_CONTAINMENT_EDGE', $run->getErrorOutput(), 'the failure does not say what to change');
    }

    public function test_a_refusal_is_still_recorded_as_one(): void
    {
        $this->curl("printf '404'");

        $run = $this->runScript(['DOCUP_CONTAINMENT_SCHEME' => 'https']);

        $this->assertSame(0, $run->getExitCode(), $run->getErrorOutput().$run->getOutput());
        $this->assertStringContainsString('--status=404', (string) @file_get_contents($this->bin.'/recorded'));
    }

    private function curl(string $body): void
    {
        file_put_contents($this->bin.'/curl', "#!/bin/sh\n".$body."\n");
        chmod($this->bin.'/curl', 0o755);
    }

    /** @param  array<string, string>  $env */
    private function runScript(array $env): Process
    {
        $run = new Process(['sh', base_path('deploy/containment-self-test.sh')], base_path(), [
            ...$env,
            'PATH' => $this->bin.':'.(string) getenv('PATH'),
            'ARTISAN' => $this->bin.'/artisan',
            'DOCUP_CONTAINMENT_WAIT' => '0',
        ]);
        $run->run();

        return $run;
    }
}
