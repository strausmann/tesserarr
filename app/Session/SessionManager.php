<?php

// SPDX-FileCopyrightText: 2026 Björn Strausmann and Tesserarr contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Session;

use Illuminate\Session\CookieSessionHandler;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Session\SessionManager as FrameworkSessionManager;
use Illuminate\Session\Store;
use SessionHandlerInterface;

/** Builds the merging store for every session that is kept on the server (ADR-0043). */
final class SessionManager extends FrameworkSessionManager
{
    protected function createDatabaseDriver()
    {
        return $this->buildSession(new DatabaseSessionHandler(
            $this->getDatabaseConnection(), (string) $this->config->get('session.table'), (int) $this->config->get('session.lifetime'), $this->container
        ));
    }

    /**
     * @param  SessionHandlerInterface  $handler
     * @return Store
     */
    protected function buildSession($handler)
    {
        // A cookie session is the browser's copy; there is nothing stored to merge with.
        if ($handler instanceof CookieSessionHandler || $handler instanceof NullSessionHandler) {
            return parent::buildSession($handler);
        }

        $name = (string) $this->config->get('session.cookie');

        return $this->config->get('session.encrypt')
            ? new MergingEncryptedStore($name, $handler, $this->container->make('encrypter'), null, 'json')
            : new MergingStore($name, $handler, null, 'json');
    }
}
