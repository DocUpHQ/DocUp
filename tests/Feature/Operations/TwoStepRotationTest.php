<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Credentials\EnvelopeCipher;
use App\Credentials\EnvelopeEncrypter;
use App\Credentials\SealedText;
use App\Models\User;
use App\Operations\KeyRotation;
use App\Operations\SealedRecord;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\EncryptException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * 🛑 RM-291: a key rotation reaches what the framework seals (§9.1.7, §15.2).
 *
 * The rotation covered the eight families DocUp designed and passed by the two
 * values Laravel's own encrypter sealed. It reported nothing stranded, the
 * operator retired the old key as the manual says, and from then on nobody
 * with two-step sign-in could sign in.
 */
final class TwoStepRotationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /** The procedure of `keys.md`, to its last step, and then a sign-in. */
    #[Test]
    public function a_person_signs_in_with_a_code_after_the_old_key_is_gone(): void
    {
        $person = $this->enrolled();
        $secret = $this->secretOf($person);
        $before = SealedText::unpack((string) $person->two_factor_secret);

        $this->changeTheKey(keepOld: true);
        $this->assertSame(0, Artisan::call('docup:keys:rotate', ['--confirm' => true]));
        $this->changeTheKey(keepOld: false);

        $after = SealedText::unpack((string) $person->refresh()->two_factor_secret);

        $this->assertNotNull($before);
        $this->assertNotNull($after);
        $this->assertSame($before->ciphertext, $after->ciphertext, '🛑 the rotation sealed the secret again, so it held it readable');
        $this->assertNotSame($before->wrappedKey, $after->wrappedKey);

        $this->post('/login', ['email' => $person->email, 'password' => 'correct horse battery staple'])->assertRedirect('/two-factor-challenge');
        $this->post('/two-factor-challenge', ['code' => app(Google2FA::class)->getCurrentOtp($secret)])->assertSessionHasNoErrors();

        $this->assertAuthenticatedAs($person);
        $this->assertCount(8, $person->recoveryCodes());
    }

    /** A value sealed before the upgrade opens, and the upgrade puts it in an envelope. */
    #[Test]
    public function the_upgrade_moves_what_was_sealed_before_it_and_back(): void
    {
        $person = $this->enrolled();
        $legacy = Crypt::encrypt('JBSWY3DPEHPK3PXP');
        $lost = Crypt::encrypt('x').'broken';
        $person->forceFill(['two_factor_secret' => $legacy, 'two_factor_recovery_codes' => $lost])->save();

        $this->assertSame('JBSWY3DPEHPK3PXP', $this->secretOf($person));

        $this->migrate('up');
        $person->refresh();

        $this->assertNotNull(SealedText::unpack((string) $person->two_factor_secret));
        $this->assertSame('JBSWY3DPEHPK3PXP', $this->secretOf($person));
        $this->assertSame($lost, $person->two_factor_recovery_codes, 'a value no key opens was changed');

        $sealed = $person->two_factor_secret;
        $this->migrate('up');
        $this->assertSame($sealed, $person->refresh()->two_factor_secret, 'a second run sealed an envelope again');

        $this->migrate('down');
        $this->assertSame('JBSWY3DPEHPK3PXP', Crypt::decrypt((string) $person->refresh()->two_factor_secret));
    }

    /**
     * 🛑 A value the upgrade could not convert keeps the old key alive: the
     * command fails, which is what the manual says to check before removing it.
     */
    #[Test]
    public function a_value_that_is_not_an_envelope_is_reported_as_stranded(): void
    {
        $person = $this->enrolled();
        $person->forceFill(['two_factor_secret' => Crypt::encrypt('JBSWY3DPEHPK3PXP')])->save();

        $report = (new KeyRotation(EnvelopeCipher::fromConfig()))->run(commit: true);
        $families = array_column($report['families'], null, 'table');

        $this->assertSame(1, $families[SealedRecord::TwoStepSignIn->table()]['stranded']);
        $this->assertSame(1, Artisan::call('docup:keys:rotate'));
        $this->assertStringContainsString('docup:users:reset-two-step', Artisan::output());
    }

    /** One kind of sealed value does not open as another, and only strings are sealed. */
    #[Test]
    public function an_envelope_opens_only_as_what_it_was_sealed_as(): void
    {
        $sealed = (new EnvelopeEncrypter(EnvelopeCipher::directoryEntryAad(str_repeat('a', 16))))->encrypt('uid=dana');

        try {
            (new EnvelopeEncrypter(EnvelopeCipher::directoryEntryAad(str_repeat('b', 16))))->decrypt($sealed);
            $this->fail('🛑 one reader\'s entry opened as another\'s');
        } catch (DecryptException $refused) {
            $this->assertStringNotContainsString('uid=dana', $refused->getMessage());
        }

        $this->expectException(EncryptException::class);
        Fortify::currentEncrypter()->encrypt(['not', 'a', 'string']);
    }

    /** The way back for somebody who has lost their codes: a dry run, then the change and its audit event. */
    #[Test]
    public function an_operator_resets_two_step_sign_in(): void
    {
        $person = $this->enrolled();

        $this->assertSame(0, Artisan::call('docup:users:reset-two-step', ['email' => $person->email]));
        $this->assertNotNull($person->refresh()->two_factor_secret, 'a run without --confirm changed the account');

        $this->assertSame(0, Artisan::call('docup:users:reset-two-step', ['email' => $person->email, '--confirm' => true]));
        $person->refresh();

        $this->assertNull($person->two_factor_secret);
        $this->assertNull($person->two_factor_recovery_codes);
        $this->assertNull($person->two_factor_confirmed_at);
        $this->assertSame(1, DB::table('audit_events')->where('action', 'user.two_factor.reset')->where('subject_id', $person->id)->count());

        $this->assertSame(0, Artisan::call('docup:users:reset-two-step', ['email' => $person->email, '--confirm' => true]));
        $this->assertStringContainsString('nothing to reset', Artisan::output());
        $this->assertSame(1, Artisan::call('docup:users:reset-two-step', ['email' => 'nobody@example.test', '--confirm' => true]));
    }

    private function enrolled(): User
    {
        $person = User::query()->create([
            'name' => 'Dana',
            'email' => 'two-step-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'correct horse battery staple',
        ]);
        app(EnableTwoFactorAuthentication::class)($person);
        $person->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $person->refresh();
    }

    private function secretOf(User $person): string
    {
        $secret = Fortify::currentEncrypter()->decrypt((string) $person->two_factor_secret);
        $this->assertIsString($secret);

        return $secret;
    }

    /** Generates a key and demotes the configured one, or retires every earlier one. */
    private function changeTheKey(bool $keepOld): void
    {
        if ($keepOld) {
            config(['app.previous_keys' => [config('app.key')], 'app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        } else {
            config(['app.previous_keys' => []]);
        }

        app()->forgetInstance('encrypter');
        Crypt::clearResolvedInstances();
    }

    /** @param  'up'|'down'  $direction */
    private function migrate(string $direction): void
    {
        $step = [require database_path('migrations/2026_12_16_090000_seal_two_step_secrets_in_envelopes.php'), $direction];
        $this->assertIsCallable($step);
        $step();
    }
}
