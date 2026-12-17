<?php

declare(strict_types=1);
/**
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2024, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace SP\Domain\Auth\Providers\Ldap;

use Laminas\Ldap\Exception\LdapException as LaminasLdapException;
use Laminas\Ldap\Ldap as LaminasLdap;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Auth\Ports\LdapConnectionHandler;
use SP\Domain\Core\Events\EventDispatcherInterface;

use function SP\__u;

/**
 * Class LdapConnection
 */
final class LdapConnection implements LdapConnectionHandler
{
    private const TIMEOUT_SECONDS    = 10;
    private const RECONNECT_ATTEMPTS = 3;

    private bool $isSetup = false;

    public function __construct(
        private readonly LaminasLdap              $ldap,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly bool                     $debug = false
    ) {
    }

    /**
     * Connects to LDAP server using authentication
     *
     * @param LdapParams $ldapParams
     * @param string|null $username
     * @param string|null $password
     *
     * @throws LdapException
     */
    public function connect(LdapParams $ldapParams, ?string $username = null, ?string $password = null): void
    {
        if (!$this->isSetup) {
            $this->setUp($ldapParams);
        }

        try {
            // Use ?? (not ?:): a not-provided (null) username/password is the
            // service/search bind and legitimately uses the configured bind DN and
            // password. But a *provided-but-empty* user password must be passed
            // verbatim so the bind fails — never fall back to the service-account
            // password (which would let an empty password authenticate a user).
            $this->ldap->bind($username ?? $ldapParams->getBindDn(), $password ?? $ldapParams->getBindPass());

            $this->eventDispatcher->notify(new Event('ldap.check.connection', $this, EventMessage::build(__u('LDAP connection OK'))));
        } catch (LaminasLdapException $e) {
            $this->eventDispatcher->notify(new Event('exception', $e));

            $this->eventDispatcher->notify(new Event(
                'ldap.bind',
                $this,
                EventMessage::build(__u('LDAP connection error'))
                                ->addDetail('LDAP ERROR', $e->getMessage())
                                ->addDetail('LDAP DN', $username)
            ));

            // Taken from the exception: the connection is dropped before it is thrown, and asked
            // afterwards it answers "no error". A wrong password then looked like a failure of the
            // directory, which is told to the user and never counted as an attempt.
            throw LdapException::error(__u('LDAP connection error'), $e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * @throws LdapException
     */
    private function setUp(LdapParams $ldapParams): void
    {
        if ($this->debug) {
            @ldap_set_option(null, LDAP_OPT_DEBUG_LEVEL, 7);
        }

        try {
            $this->ldap->setOptions(
                [
                    'host' => $ldapParams->getServer(),
                    'port' => $ldapParams->getPort(),
                    // The host no longer carries the scheme, so the transport has to be stated.
                    // Laminas only appends the port when it builds the connect string itself,
                    // which it does exactly when the host has no scheme of its own.
                    'useSsl' => $ldapParams->isSslEnabled(),
                    'useStartTls' => $ldapParams->isTlsEnabled(),
                    'username' => $ldapParams->getBindDn(),
                    'password' => $ldapParams->getBindPass(),
                    'networkTimeout' => self::TIMEOUT_SECONDS,
                    'reconnectAttempts' => self::RECONNECT_ATTEMPTS,
                ]
            );

            $this->isSetup = true;
        } catch (LaminasLdapException $e) {
            throw LdapException::error($e->getMessage(), null, $e->getCode(), $e);
        }
    }
}
