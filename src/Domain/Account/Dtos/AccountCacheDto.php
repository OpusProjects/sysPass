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

namespace SP\Domain\Account\Dtos;

use SP\Domain\Account\Models\AccountPermissionItem;

/**
 * Class AccountCacheDto
 */
readonly class AccountCacheDto
{
    /**
     * AccountCacheDto constructor.
     *
     * @param int $accountId
     * @param AccountPermissionItem[] $users
     * @param AccountPermissionItem[] $userGroups
     * @param int $time The edit date of the account this was read for, which says when it is old
     */
    public function __construct(
        private int   $accountId,
        private array $users,
        private array $userGroups,
        private int   $time = 0
    ) {
    }

    public function getAccountId(): int
    {
        return $this->accountId;
    }

    /**
     * @return AccountPermissionItem[]
     */
    public function getUsers(): array
    {
        return $this->users;
    }

    /**
     * @return AccountPermissionItem[]
     */
    public function getUserGroups(): array
    {
        return $this->userGroups;
    }

    public function getTime(): int
    {
        return $this->time;
    }
}
