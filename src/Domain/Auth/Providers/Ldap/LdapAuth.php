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

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Ports\LdapAuthService;
use SP\Domain\Auth\Ports\LdapService;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Events\EventDispatcherInterface;

use function SP\__u;
use function SP\processException;

/**
 * Class LdapBase
 */
final readonly class LdapAuth implements LdapAuthService
{
    /**
     * LdapBase constructor.
     *
     * @param LdapService $ldap
     * @param EventDispatcherInterface $eventDispatcher
     * @param ConfigDataInterface $configData
     */
    public function __construct(
        private LdapService              $ldap,
        private EventDispatcherInterface $eventDispatcher,
        private ConfigDataInterface      $configData
    ) {
    }

    /**
     * Authenticate using user's data
     *
     * @param UserLoginDto $userLoginDto
     * @return LdapAuthData
     */
    public function authenticate(UserLoginDto $userLoginDto): LdapAuthData
    {
        $ldapAuthData = new LdapAuthData($this->isAuthGranted());

        try {
            $ldapAuthData->setServer($this->ldap->getServer());

            $this->ofTheDirectory(fn() => $this->ldap->connect());

            $userLogin = $userLoginDto->getLoginUser() ?? '';
            $attributes = $this->getAttributes($userLogin, $ldapAuthData);
            $dn = $ldapAuthData->getDn() ?? '';

            // Check whether the account is locked or expired
            if ($ldapAuthData->getExpire() > 0) {
                $ldapAuthData->setStatusCode(LdapAuthService::ACCOUNT_EXPIRED);

                return $ldapAuthData->fail();
            }

            // Looked up now, while the service account is the one connected, and told once the
            // password is known to be right. Told before, anybody could ask which logins exist, and
            // the passwords tried on them were not counted.
            $groupFailure = null;

            try {
                $ldapAuthData->setInGroup(
                    $this->ofTheDirectory(
                        fn() => $this->ldap->isUserInGroup(
                            $dn,
                            // The uid of the entry that was found and not what was typed,
                            // which may be another of its attributes
                            (string)($attributes->get('uid') ?? $userLogin),
                            (array)$attributes->get('group')
                        )
                    )
                );
            } catch (LdapException $e) {
                $groupFailure = $e;
            }

            // Connecting without a DN is anonymous, and works with any password
            if ($dn !== '') {
                $this->ldap->connect($dn, $userLoginDto->getLoginPass());
            }

            if ($groupFailure !== null) {
                throw $groupFailure;
            }

            if ($dn === '' || !$ldapAuthData->isInGroup()) {
                $ldapAuthData->setStatusCode(LdapAuthService::ACCOUNT_NO_GROUPS);

                return $ldapAuthData->fail();
            }

            return $ldapAuthData->success();
        } catch (LdapException $e) {
            processException($e);

            $ldapAuthData->setStatusCode($e->getCode());
        }

        return $ldapAuthData->fail();
    }

    /**
     * Indicates whether it is required to access the application
     *
     * @return bool
     */
    public function isAuthGranted(): bool
    {
        return !$this->configData->isLdapDatabaseEnabled();
    }

    /**
     * Get the user's attributes.
     *
     * @param string $userLogin
     * @param LdapAuthData $ldapAuthData
     * @return AttributeCollection with the available attributes and their values
     * @throws LdapException
     */
    private function getAttributes(string $userLogin, LdapAuthData $ldapAuthData): AttributeCollection
    {
        $filter = $this->ldap->getUserDnFilter($userLogin);
        $attributes = $this->ofTheDirectory(fn() => $this->ldap->actions()->getAttributes($filter));

        if ($attributes->count() === 0) {
            $this->eventDispatcher->notify(new Event(
                'ldap.getAttributes',
                $this,
                EventMessage::build()
                                ->addDescription(__u('Error while searching the user on LDAP'))
                                ->addDetail(
                                    'LDAP FILTER',
                                    $filter
                                )
            ));

            throw LdapException::error(
                __u('Error while searching the user on LDAP'),
                null,
                LdapCodeEnum::NO_SUCH_OBJECT->value
            );
        }

        if (!empty($attributes->get('fullname'))) {
            $ldapAuthData->setName((string)$attributes->get('fullname'));
        } else {
            $name = trim(
                sprintf('%s %s', $attributes->get('name', ''), $attributes->get('sn', ''))
            );

            $ldapAuthData->setName($name);
        }

        $mail = $attributes->get('mail');

        if ($mail !== null) {
            $ldapAuthData->setEmail((string)(is_array($mail) ? $mail[0] : $mail));
        }

        // The same value both times: reading the attribute raw here instead handed null to a
        // string parameter when a directory answered without a dn, and the TypeError that raised
        // is not an LdapException, so authenticate() did not catch it — the request died rather
        // than the sign-in failing. An empty dn belongs to no group, so it fails closed.
        $dn = (string)($attributes->get('dn') ?? '');

        $ldapAuthData->setDn($dn);
        $ldapAuthData->setExpire((int)($attributes->get('expire') ?? 0));

        return $attributes;
    }

    /**
     * Run a step that depends on the settings and not on who signs in.
     *
     * The directory answers the same codes when the service account or the required group is wrong
     * as when the user is. Those two codes mean a wrong login to whoever reads them, and a mistake
     * in the settings would be counted against everybody who tries.
     *
     * @template T
     * @param callable():T $step
     * @return T
     * @throws LdapException
     */
    private function ofTheDirectory(callable $step): mixed
    {
        try {
            return $step();
        } catch (LdapException $e) {
            if (in_array(
                $e->getCode(),
                [LdapCodeEnum::INVALID_CREDENTIALS->value, LdapCodeEnum::NO_SUCH_OBJECT->value],
                true
            )) {
                throw LdapException::error(
                    $e->getMessage(),
                    $e->getHint(),
                    LdapCodeEnum::OPERATIONS_ERROR->value,
                    $e
                );
            }

            throw $e;
        }
    }
}
