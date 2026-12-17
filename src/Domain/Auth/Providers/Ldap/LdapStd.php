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

/** @noinspection PhpComposerExtensionStubsInspection */

namespace SP\Domain\Auth\Providers\Ldap;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;

use function SP\__u;

/**
 * Class LdapStd
 *
 * LDAP authentication based on a standard implementation
 *
 * @package SP\Auth\Ldap
 */
final class LdapStd extends LdapBase
{
    private const DEFAULT_FILTER_USER_OBJECT      = '(|(objectClass=inetOrgPerson)(objectClass=person)(objectClass=simpleSecurityObject))';
    private const DEFAULT_FILTER_GROUP_OBJECT     = '(|(objectClass=groupOfNames)(objectClass=groupOfUniqueNames)(objectClass=posixGroup)(objectClass=group))';
    public const  DEFAULT_FILTER_USER_ATTRIBUTES  = ['samaccountname', 'cn', 'uid', 'userPrincipalName'];
    public const  DEFAULT_FILTER_GROUP_ATTRIBUTES = ['memberOf', 'groupMembership'];

    /**
     * @inheritDoc
     * @throws LdapException
     */
    public function getGroupMembershipIndirectFilter(): string
    {
        $filter = $this->getUserObjectFilter();

        if ($this->isAnyGroup()) {
            return $filter;
        }

        if (empty($this->ldapParams->getFilterGroupAttributes())) {
            $attributes = self::DEFAULT_FILTER_GROUP_ATTRIBUTES;
        } else {
            $attributes = $this->ldapParams->getFilterGroupAttributes();
        }

        return sprintf("(&(|%s)%s)", LdapUtil::getAttributesForFilter($attributes, $this->getGroupDn()), $filter);
    }

    /**
     * @return string
     */
    private function getUserObjectFilter(): string
    {
        if (empty($this->ldapParams->getFilterUserObject())) {
            return self::DEFAULT_FILTER_USER_OBJECT;
        }

        return $this->ldapParams->getFilterUserObject();
    }

    /**
     * @inheritDoc
     */
    public function getUserDnFilter(string $userLogin): string
    {
        if (empty($this->ldapParams->getFilterUserAttributes())) {
            $attributes = self::DEFAULT_FILTER_USER_ATTRIBUTES;
        } else {
            $attributes = $this->ldapParams->getFilterUserAttributes();
        }

        $filter = $this->getUserObjectFilter();

        return sprintf("(&(|%s)%s)", LdapUtil::getAttributesForFilter($attributes, $userLogin), $filter);
    }

    /**
     * @inheritDoc
     * @param string[] $groupsDn
     * @throws LdapException
     */
    public function isUserInGroup(string $userDn, string $userLogin, array $groupsDn): bool
    {
        // Check whether the group filter is set or the group matches
        // the user's groups
        if ($this->isAnyGroup()
            || in_array($this->getGroupDn(), $groupsDn, true)
        ) {
            $this->eventDispatcher->notify(new Event(
                'ldap.check.group',
                $this,
                EventMessage::build()
                                ->addDescription(__u('User in group verified'))
                                ->addDetail(__u('User'), $userDn)
                                ->addDetail(__u('Group'), $this->ldapParams->getGroup())
            ));

            return true;
        }

        return $this->checkUserInGroupByFilter($userDn, $userLogin);
    }

    /**
     * @param string $userDn
     * @param string $userUid
     *
     * @return bool
     * @throws LdapException
     */
    private function checkUserInGroupByFilter(string $userDn, string $userUid): bool
    {
        $filter = $this->getGroupMembershipDirectFilter($userDn, $userUid);

        // A group set by its DN is that entry and no other. Looked up by name on the whole directory,
        // the members of any other group with the same name were let in as well.
        $searchBase = $this->isGroupDn() ? $this->ldapParams->getGroup() : null;

        if ($this->ldapActions->getObjects($filter, ['dn'], $searchBase)->getCount() === 0) {
            $this->eventDispatcher->notify(new Event(
                'ldap.check.group',
                $this,
                EventMessage::build()
                                ->addDescription(__u('User does not belong to the group'))
                                ->addDetail(__u('User'), $userDn)
                                ->addDetail(__u('Group'), $this->getGroupFromParams())
                                ->addDetail('LDAP FILTER', $filter)
            ));

            return false;
        }

        $this->eventDispatcher->notify(new Event(
            'ldap.check.group',
            $this,
            EventMessage::build()
                            ->addDescription(__u('User in group verified'))
                            ->addDetail(__u('User'), $userDn)
                            ->addDetail(__u('Group'), $this->getGroupFromParams())
        ));

        return true;
    }

    /**
     * @inheritDoc
     */
    public function getGroupMembershipDirectFilter(?string $userDn = null, ?string $userUid = null): string
    {
        if ($this->isAnyGroup()) {
            return $this->getUserObjectFilter();
        }

        $groupName = ldap_escape($this->getGroupFromParams(), '', LDAP_ESCAPE_FILTER);
        $member = $userDn !== null ? ldap_escape($userDn, '', LDAP_ESCAPE_FILTER) : '*';
        // The groups of a POSIX directory list the uid of their members, the others list their DN
        $memberUid = $userUid !== null ? ldap_escape($userUid, '', LDAP_ESCAPE_FILTER) : $member;

        return sprintf(
            '(&(cn=%s)(|(memberUid=%s)(member=%s)(uniqueMember=%s))%s)',
            $groupName,
            $memberUid,
            $member,
            $member,
            $this->getGroupObjectFilter()
        );
    }

    /**
     * @inheritDoc
     */
    public function getGroupObjectFilter(): string
    {
        if (empty($this->ldapParams->getFilterGroupObject())) {
            return self::DEFAULT_FILTER_GROUP_OBJECT;
        }

        return $this->ldapParams->getFilterGroupObject();
    }

    /**
     * Get the LDAP server to use
     *
     * @return string
     */
    protected function pickServer(): string
    {
        return $this->ldapParams->getServer();
    }
}
