<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Session;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Session\SessionManager as IlluminateSessionManager;

/**
 * Laravel's session manager, building DocUp's binary-safe stores.
 *
 * Bound as `session` in the application service provider's `register()`.
 * The two builders below mirror Illuminate's exactly apart from the class, so
 * every driver, the custom ones included, gets a store that keeps binary keys
 * intact. {@see BinarySafeJson} says why that matters.
 */
final class SessionManager extends IlluminateSessionManager
{
    /**
     * The database driver, without the raw address and user agent (RM-216).
     *
     * @return \Illuminate\Session\Store
     */
    protected function createDatabaseDriver()
    {
        return $this->buildSession(new AddresslessDatabaseSessionHandler(
            $this->getDatabaseConnection(),
            $this->text('session.table'),
            $this->minutes(),
            $this->container,
        ));
    }

    /**
     * @param  \SessionHandlerInterface  $handler
     * @return Store|EncryptedStore
     */
    protected function buildSession($handler)
    {
        if ($this->config->get('session.encrypt')) {
            return $this->buildEncryptedSession($handler);
        }

        return new Store(
            $this->text('session.cookie'),
            $handler,
            null,
            $this->text('session.serialization', 'php'),
        );
    }

    /**
     * @param  \SessionHandlerInterface  $handler
     * @return EncryptedStore
     */
    protected function buildEncryptedSession($handler)
    {
        return new EncryptedStore(
            $this->text('session.cookie'),
            $handler,
            $this->container->make(Encrypter::class),
            null,
            $this->text('session.serialization', 'php'),
        );
    }

    /**
     * A session setting that must be text, read as text.
     *
     * 🛑 Refused rather than cast: a session cookie name or table that is
     * not a string is a broken configuration, and casting it would invent a
     * name nobody chose (§9.4, level 9 here since RM-777).
     *
     * @throws \UnexpectedValueException when the setting is not a non-empty string
     */
    private function text(string $key, ?string $default = null): string
    {
        $value = $this->config->get($key, $default);

        if (! is_string($value) || $value === '') {
            throw new \UnexpectedValueException("{$key} must be a non-empty string");
        }

        return $value;
    }

    /**
     * The session lifetime, in minutes.
     *
     * @throws \UnexpectedValueException when `session.lifetime` is not a number
     */
    private function minutes(): int
    {
        $value = $this->config->get('session.lifetime');

        if (! is_numeric($value)) {
            throw new \UnexpectedValueException('session.lifetime must be a number of minutes');
        }

        return (int) $value;
    }
}
