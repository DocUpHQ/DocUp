<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| The fixture for tests/Browser/sign-in.test.mjs (RM-21, RM-24)
|------------------------------------------------------------------------------
|
| One organisation, and one person who holds a role in it, with a password made
| for this run. It prints one line of JSON, which the browser test reads from
| its own pipe, so the password never reaches a CI log.
|
| 🛑 The password is random per run and never committed (CLAUDE.md rule 6).
| The script writes rows, so it is for a disposable stack: CI's edge job, or a
| development stack. Never run it against an installation people use.
|
| 🛑 Every `use` comes before the bootstrap, as in deploy/seed-edge-fixture.php,
| which records what moving the `require` above them broke.
*/

use App\Auth\Role;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$suffix = bin2hex(random_bytes(4));
$password = bin2hex(random_bytes(16));

$organisation = Organisation::query()->create([
    'name' => 'Browser Sign-in '.$suffix,
    'slug' => 'browser-'.$suffix,
]);

$person = User::query()->create([
    'name' => 'Browser Sign-in',
    'email' => 'browser-'.$suffix.'@example.com',
    'password' => Hash::make($password),
]);

// An organisation member: a role that needs no MFA enrolment unless the
// installation demands it of everyone, so the journey ends on the landing page.
DB::table('role_assignments')->insert([
    'id' => Uuid::toBytes(Uuid::v7()),
    'organisation_id' => $organisation->id,
    'subject_type' => 'user',
    'subject_id' => $person->id,
    'scope_type' => 'organisation',
    'scope_id' => $organisation->id,
    'role' => Role::OrgMember->value,
    'source' => 'manual',
    'created_at' => now(),
    'updated_at' => now(),
]);

// A second person, with two-factor authentication on, for the recovery code.
$recoveryCode = bin2hex(random_bytes(5)).'-'.bin2hex(random_bytes(5));
$withTwoFactor = User::query()->create([
    'name' => 'Browser Two-factor',
    'email' => 'browser-2fa-'.$suffix.'@example.com',
    'password' => Hash::make($password),
]);
$withTwoFactor->forceFill([
    'two_factor_secret' => Fortify::currentEncrypter()->encrypt(app(TwoFactorAuthenticationProvider::class)->generateSecretKey()),
    'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode([$recoveryCode], JSON_THROW_ON_ERROR)),
    'two_factor_confirmed_at' => now(),
])->save();

echo json_encode([
    'email' => $person->email,
    'password' => $password,
    // What the e-mailed link carries.
    'reset_token' => Password::broker()->createToken($person),
    'two_factor' => ['email' => $withTwoFactor->email, 'recovery_code' => $recoveryCode],
    'organisation' => ['slug' => $organisation->slug, 'name' => $organisation->name],
], JSON_THROW_ON_ERROR), "\n";
