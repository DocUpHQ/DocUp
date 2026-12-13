<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Session;

use App\Models\User;
use App\Session\AddresslessDatabaseSessionHandler;
use App\Session\EncryptedStore;
use App\Session\SessionManager;
use App\Session\Store;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Session\Store as IlluminateStore;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 🛑 A binary string survives the JSON session store.
 *
 * Laravel's own store turned every byte that is not UTF-8 into U+FFFD, and
 * DocUp's keys are raw bytes, so the signed-in person's key came back
 * corrupted on the request after sign-in. These tests write through the real
 * session service and read back through a FRESH store over the same handler,
 * which is what the next request does. Reading the store that wrote would pass
 * however broken the encoding was, because it never decodes anything.
 */
final class BinarySessionTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('session.serialization', 'json');
    }

    public function test_the_session_service_builds_the_binary_safe_stores(): void
    {
        $this->assertInstanceOf(SessionManager::class, app('session'));

        Config::set('session.encrypt', true);
        $this->assertInstanceOf(EncryptedStore::class, $this->manager()->driver('array'));

        Config::set('session.encrypt', false);
        $this->assertInstanceOf(Store::class, $this->manager()->driver('array'));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function encryption(): iterable
    {
        yield 'encrypted, the default' => [true];
        yield 'plain' => [false];
    }

    #[DataProvider('encryption')]
    public function test_a_raw_key_survives_a_round_trip_through_the_array_driver(bool $encrypt): void
    {
        Config::set('session.encrypt', $encrypt);

        $key = random_bytes(16);
        $text = 'plain text, and ünïcödé';

        $read = $this->roundTrip($this->manager()->driver('array'), [
            'key' => $key,
            'nested' => ['deeper' => [$key, $text]],
            'text' => $text,
        ]);

        $this->assertSame($key, $read->get('key'));
        $this->assertSame([$key, $text], $read->get('nested.deeper'));
        $this->assertSame($text, $read->get('text'));
    }

    /**
     * The driver `.env.example` ships, and the one that failed: the guard's
     * own key, written and read back as the next request would.
     */
    public function test_the_signed_in_persons_key_survives_the_database_driver(): void
    {
        Config::set('session.encrypt', true);

        $person = User::factory()->create();
        $this->actingAs($person);

        $guardKey = 'login_web_'.sha1(SessionGuard::class);

        $read = $this->roundTrip($this->manager()->driver('database'), [$guardKey => $person->id]);

        $this->assertSame($person->id, $read->get($guardKey));

        // And the row the database handler wrote names the same person.
        $this->assertSame(
            1,
            DB::table('sessions')->where('id', $read->getId())->where('user_id', $person->id)->count(),
        );
    }

    /**
     * 🛑 RM-216 (P40-F6, §8.22.2): the session row holds no raw address and no
     * user agent, even when the request carries both.
     */
    public function test_the_session_row_holds_no_address_or_user_agent(): void
    {
        $this->app->instance('request', Request::create('/', 'GET', server: [
            'REMOTE_ADDR' => '203.0.113.77',
            'HTTP_USER_AGENT' => 'RM-216 probe agent',
        ]));

        $person = User::factory()->create();
        $this->actingAs($person);

        $store = $this->manager()->driver('database');
        $store->start();
        $store->put('probe', 'value');
        $store->save();

        $row = DB::table('sessions')->where('id', $store->getId())->first();

        $this->assertNotNull($row, 'the database handler wrote no row');
        $this->assertSame($person->id, $row->user_id, 'the control: the row is this request\'s');
        $this->assertNull($row->ip_address);
        $this->assertNull($row->user_agent);
    }

    /**
     * The override itself: it returns the handler, for the parent's chained
     * call, and leaves the payload as it found it.
     */
    public function test_the_handler_adds_no_request_information(): void
    {
        $handler = new AddresslessDatabaseSessionHandler(DB::connection(), 'sessions', 120, $this->app);
        $payload = ['payload' => 'x', 'last_activity' => 1];

        $this->assertSame($handler, $handler->addRequestInformation($payload));
        $this->assertSame(['payload' => 'x', 'last_activity' => 1], $payload);
    }

    /**
     * Valid UTF-8 is stored exactly as Laravel stores it, so a session written
     * before this change reads back the same and nothing is migrated.
     */
    public function test_text_is_stored_exactly_as_before(): void
    {
        Config::set('session.encrypt', false);

        $store = $this->manager()->driver('array');
        $store->start();
        $store->put('text', 'nothing binary here');
        $store->save();

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $store->getHandler()->read($store->getId()), true);

        $this->assertSame('nothing binary here', $payload['text']);
    }

    private function manager(): SessionManager
    {
        $manager = app('session');
        $this->assertInstanceOf(SessionManager::class, $manager);

        // A driver is built once and cached; the tests change the config.
        $manager->forgetDrivers();

        return $manager;
    }

    /**
     * Write through one store, then read through a fresh one over the same
     * handler, as the next request would.
     *
     * @param  array<string, mixed>  $values
     */
    private function roundTrip(IlluminateStore $writer, array $values): IlluminateStore
    {
        $writer->start();

        foreach ($values as $name => $value) {
            $writer->put($name, $value);
        }

        $writer->save();

        $handler = $writer->getHandler();
        $manager = app('session');

        /** @var IlluminateStore $reader */
        $reader = (fn (\SessionHandlerInterface $handler): IlluminateStore => $this->buildSession($handler))->call($manager, $handler);
        $reader->setId($writer->getId());
        $reader->start();

        return $reader;
    }
}
