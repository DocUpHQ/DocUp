<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 An account may always keep its own address when it saves its profile (RM-269).
 *
 * The uniqueness rule excluded the account's own row with
 * `Rule::unique('users')->ignore($user->id)`, which round-trips the id through
 * a string rule. A binary key holding `[…]` or `\` came back changed, so the
 * account's own row was counted and the person was told their address was
 * taken. About one account in 375 had such an id; CI met one as a flake.
 */
final class ProfileOwnAddressTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Ids carrying each byte the string rule mangles, plus a plain control.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function ids(): iterable
    {
        $prefix = "\x01\x93\xaa\xbb\xcc\xdd\x70\x01";

        yield 'plain' => [$prefix."\x81\x02\x03\x04\x05\x06\x07\x08"];
        yield 'brackets: read as a field reference' => [$prefix."\x81\x5b\x03\x04\x5d\x06\x07\x08"];
        yield 'backslash: eaten by stripslashes' => [$prefix."\x81\x5c\x2e\x04\x05\x06\x07\x08"];
        yield 'quote and comma' => [$prefix."\x81\x22\x2c\x04\x05\x06\x07\x08"];
    }

    #[Test]
    #[DataProvider('ids')]
    public function an_account_keeps_its_own_address_whatever_bytes_its_id_holds(string $id): void
    {
        $person = $this->accountWithId($id, 'own-'.bin2hex(random_bytes(4)).'@example.test');

        $this->actingAs($person)->put('/user/profile-information', [
            'name' => 'Renamed',
            'email' => $person->email,
        ])->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $person->fresh()?->name);
    }

    #[Test]
    #[DataProvider('ids')]
    public function another_accounts_address_is_still_refused(string $id): void
    {
        $other = User::factory()->create();
        $person = $this->accountWithId($id, 'mine-'.bin2hex(random_bytes(4)).'@example.test');

        $this->actingAs($person)->put('/user/profile-information', [
            'name' => $person->name,
            'email' => $other->email,
            'current_password' => 'password',
        ])->assertSessionHasErrorsIn('updateProfileInformation', ['email']);

        $this->assertNotSame($other->email, $person->fresh()?->email);
    }

    private function accountWithId(string $id, string $email): User
    {
        $person = User::factory()->make(['email' => $email]);
        $person->setAttribute($person->getKeyName(), $id);
        $person->save();

        $this->assertSame(bin2hex($id), bin2hex((string) $person->getKey()), 'the crafted id must be the stored one');

        return $person;
    }
}
