<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Auth\Providers\BindingState;
use Illuminate\Support\Facades\Lang;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * §9.5.2 (RM-71): every status code the access screen can receive has a
 * message in every locale.
 *
 * The controllers flash a code and `Projects/Access` looks it up in
 * `dashboard.access.statuses`. A code with no message shows as the bare code.
 * The page still works, but the reader is back to reading an identifier, and
 * nothing else would notice.
 */
final class AccessStatusMessagesTest extends TestCase
{
    /** The files that send a status to the access screen. */
    private const array SENDERS = [
        'app/Http/Controllers/BreakGlassController.php',
        'app/Http/Controllers/Projects/AccessBindingController.php',
        'app/Http/Controllers/Projects/AccessBindingProbeController.php',
        'app/Http/Controllers/Projects/AccessBindingTestLoginController.php',
        'app/Http/Controllers/Projects/AccessPolicyController.php',
        'app/Http/Controllers/Projects/AccessPolicyRuleController.php',
        'app/Http/Controllers/Projects/AccessShareLinkController.php',
        'app/Http/Controllers/Readers/OidcCallbackController.php',
    ];

    #[Test]
    public function every_status_the_access_controllers_send_has_a_message_in_every_locale(): void
    {
        $codes = $this->codes();

        // The scan must find codes, or an emptied scan would pass vacuously.
        $this->assertContains('binding-created', $codes);
        $this->assertContains('binding-test-login-failed', $codes);
        $this->assertContains('binding-probe-failed', $codes);
        $this->assertContains('binding-disabled', $codes);

        foreach (['en', 'fr'] as $locale) {
            foreach ($codes as $code) {
                $this->assertTrue(
                    Lang::has('dashboard.access.statuses.'.$code, $locale, false),
                    "{$locale}: the access screen would show the bare code {$code}",
                );
            }
        }
    }

    /**
     * Each literal status code in the senders, and `binding-<state>` for every
     * binding state, which `AccessBindingController` builds from the state.
     *
     * @return list<string>
     */
    private function codes(): array
    {
        $codes = [];

        foreach (self::SENDERS as $path) {
            $source = (string) file_get_contents(base_path($path));
            preg_match_all("/'((?:binding|policy|rule|share-link|break-glass)-[a-z-]+)'/", $source, $found);
            array_push($codes, ...$found[1]);
        }

        foreach (BindingState::cases() as $state) {
            $codes[] = 'binding-'.$state->value;
        }

        return array_values(array_unique($codes));
    }
}
