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
            (string) $this->config->get('session.table'),
            (int) $this->config->get('session.lifetime'),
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
            $this->config->get('session.cookie'),
            $handler,
            null,
            $this->config->get('session.serialization', 'php'),
        );
    }

    /**
     * @param  \SessionHandlerInterface  $handler
     * @return EncryptedStore
     */
    protected function buildEncryptedSession($handler)
    {
        return new EncryptedStore(
            $this->config->get('session.cookie'),
            $handler,
            $this->container->make(Encrypter::class),
            null,
            $this->config->get('session.serialization', 'php'),
        );
    }
}
