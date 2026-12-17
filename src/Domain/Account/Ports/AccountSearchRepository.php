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

namespace SP\Domain\Account\Ports;

use SP\Domain\Account\Dtos\AccountSearchFilterDto;
use SP\Domain\Account\Models\AccountSearchView as AccountSearchViewModel;
use SP\Domain\Common\Ports\Repository;
use SP\Domain\Common\Dtos\QueryResult;

/**
 * Class AccountSearchRepository
 */
interface AccountSearchRepository extends Repository
{
    /**
     * Get the accounts matching a search.
     *
     * @template T of AccountSearchViewModel
     * @param AccountSearchFilterDto $accountSearchFilter
     * @return QueryResult<T>
     */
    public function getByFilter(AccountSearchFilterDto $accountSearchFilter): QueryResult;

    /**
     * @param int $userId
     * @param int $userGroupId
     */
    public function withFilterForUser(int $userId, int $userGroupId): void;

    /**
     * @param int $userGroupId
     */
    public function withFilterForGroup(int $userGroupId): void;

    /**
     * @param string $userGroupName
     */
    public function withFilterForMainGroup(string $userGroupName): void;

    /**
     * @param string $owner
     */
    public function withFilterForOwner(string $owner): void;

    /**
     * @param string $fileName
     */
    public function withFilterForFile(string $fileName): void;

    /**
     * @param int $accountId
     */
    public function withFilterForAccountId(int $accountId): void;

    /**
     * @param string $clientName
     */
    public function withFilterForClient(string $clientName): void;

    /**
     * @param string $categoryName
     */
    public function withFilterForCategory(string $categoryName): void;

    /**
     * @param string $accountName
     */
    public function withFilterForAccountNameRegex(string $accountName): void;

    public function withFilterForIsExpired(): void;

    public function withFilterForIsNotExpired(): void;

    /**
     * @param int $userId
     * @param int $userGroupId
     */
    public function withFilterForIsPrivate(int $userId, int $userGroupId): void;

    public function withFilterForIsNotPrivate(): void;
}
