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

namespace SP\Application\Auth\Services;

use SP\Domain\Auth\Providers\Ldap\LdapTypeEnum;
use SP\Domain\Auth\Dtos\LdapCheckResults;
use SP\Domain\Auth\Ports\LdapActionsService;
use SP\Application\Auth\Ports\LdapCheckService;
use SP\Domain\Auth\Ports\LdapConnectionHandler;
use SP\Domain\Auth\Ports\LdapService;
use SP\Domain\Auth\Providers\Ldap\LdapBase;
use SP\Domain\Auth\Providers\Ldap\LdapException;
use SP\Domain\Auth\Providers\Ldap\LdapParams;
use SP\Domain\Core\Events\EventDispatcherInterface;

/**
 * Class LdapCheck
 */
final readonly class LdapCheck implements LdapCheckService
{
    public function __construct(
        private LdapConnectionHandler $ldapConnection,
        private LdapActionsService $ldapActions,
        private EventDispatcherInterface $eventDispatcher
    ) {
    }

    /**
     * @throws LdapException
     */
    public function getObjectsByFilter(LdapParams $ldapParams, string $filter): LdapCheckResults
    {
        $ldap = $this->getLdapService($ldapParams);

        return new LdapCheckResults(
            self::getObjectsWithAttributes($ldap->actions(), $filter, ['dn'])
        );
    }

    /**
     * @throws LdapException
     */
    private function getLdapService(LdapParams $ldapParams): LdapService
    {
        $ldap = LdapBase::factory($this->eventDispatcher, $this->ldapConnection, $this->ldapActions, $ldapParams);
        $ldap->connect();

        return $ldap;
    }

    /**
     * @param string[] $attributes
     *
     * @return array<int|string, mixed>
     * @throws LdapException
     */
    private static function getObjectsWithAttributes(
        LdapActionsService $ldapActionsService,
        string             $filter,
        array              $attributes,
        ?string            $searchBase = null
    ): array {
        return self::ldapResultsMapper(
            iterator_to_array($ldapActionsService->getObjects($filter, $attributes, $searchBase)->getIterator()),
            $attributes
        );
    }

    /**
     * Get the values that an LDAP search found for some attributes
     *
     * Every value of every attribute: a group lists its members in one of them, and comes with its
     * own DN as well. Taking what came first showed the group among the people it was asked for.
     *
     * @param array<int|string, mixed> $data
     * @param string[] $attributes
     *
     * @return string[]
     */
    private static function ldapResultsMapper(array $data, array $attributes = ['dn']): array
    {
        // The search gives every name in lower case
        $attributes = array_flip(array_map(strtolower(...), $attributes));
        $values = [];

        foreach (array_filter($data, is_array(...)) as $entry) {
            foreach (array_intersect_key(array_change_key_case($entry), $attributes) as $value) {
                $value = array_filter((array)$value, static fn($key) => $key !== 'count', ARRAY_FILTER_USE_KEY);

                array_push($values, ...array_values($value));
            }
        }

        return array_values(array_filter($values, static fn(mixed $value) => $value !== null && $value !== ''));
    }

    /**
     * @throws LdapException
     */
    public function getObjects(LdapParams $ldapParams, bool $includeGroups = true): LdapCheckResults
    {
        $ldap = $this->getLdapService($ldapParams);

        $ldapActionsService = $ldap->actions();

        $indirectFilterItems = self::getObjectsWithAttributes(
            $ldapActionsService,
            $ldap->getGroupMembershipIndirectFilter(),
            ['dn']
        );

        $directFilterItems = self::getObjectsWithAttributes(
            $ldapActionsService,
            $ldap->getGroupMembershipDirectFilter(),
            ['member', 'memberUid', 'uniqueMember'],
            // Only that group when it is set by its DN, and not the others with the same name
            $ldapParams->getType() === LdapTypeEnum::STD && stripos($ldapParams->getGroup() ?? '', 'cn=') === 0
                ? $ldapParams->getGroup()
                : null
        );


        $ldapCheckResults = new LdapCheckResults(
            array_values(array_unique(array_merge($indirectFilterItems, $directFilterItems))),
            'person'
        );

        if ($includeGroups) {
            $ldapCheckResults->addItems(
                self::getObjectsWithAttributes($ldapActionsService, $ldap->getGroupObjectFilter(), ['dn']),
                'group'
            );
        }

        return $ldapCheckResults;
    }
}
