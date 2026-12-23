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
    /**
     * The files outside Projects/Access*.php that send a status to the
     * access screen. Every Access*.php controller is read as well, found
     * by name (RM-763, B49-4: two of them were missing from a hand list).
     */
    private const array OTHER_SENDERS = [
        'app/Http/Controllers/Readers/OidcCallbackController.php',
    ];

    /*
     * BreakGlassController is not one. Only the project page posts to it,
     * so its status returns there and is worded in `dashboard.project`
     * (RM-784, B38-9). Its words in the access group were never shown.
     */

    #[Test]
    public function every_status_the_access_controllers_send_has_a_message_in_every_locale(): void
    {
        $codes = $this->codes();

        // The scan must find codes, or an emptied scan would pass vacuously.
        $this->assertContains('binding-created', $codes);
        $this->assertContains('binding-test-login-failed', $codes);
        $this->assertContains('binding-probe-failed', $codes);
        $this->assertContains('binding-disabled', $codes);
        $this->assertContains('readers-signed-out', $codes);
        $this->assertContains('binding-password-changed', $codes);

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

        $senders = [...glob(base_path('app/Http/Controllers/Projects/Access*.php')) ?: [], ...array_map(base_path(...), self::OTHER_SENDERS)];

        foreach ($senders as $path) {
            $source = (string) file_get_contents($path);

            // The codes named in the area's own prefixes, wherever they appear.
            preg_match_all("/'((?:binding|policy|rule|share-link|break-glass)-[a-z-]+)'/", $source, $found);
            array_push($codes, ...$found[1]);

            // And every literal handed to ->with('status', ...), whatever it begins with.
            preg_match_all("/->with\\(\\s*'status'\\s*,([^;]*?)\\)\\s*;/s", $source, $statuses);

            foreach ($statuses[1] as $argument) {
                preg_match_all("/'([a-z]+(?:-[a-z]+)+)'/", $argument, $literals);
                array_push($codes, ...$literals[1]);
            }
        }

        foreach (BindingState::cases() as $state) {
            $codes[] = 'binding-'.$state->value;
        }

        return array_values(array_unique($codes));
    }
}
