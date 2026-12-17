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

namespace SP\Application\Account\Services;

use SP\Application\Application;
use SP\Domain\Account\Dtos\AccountCacheDto;
use SP\Domain\Account\Models\AccountPermissionItem;
use SP\Application\Account\Ports\AccountCacheService;
use SP\Domain\Account\Ports\AccountToUserGroupRepository;
use SP\Domain\Account\Ports\AccountToUserRepository;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Domain\Common\Services\Service;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;

/**
 * Class AccountCache
 */
final class AccountCache extends Service implements AccountCacheService
{
    public function __construct(
        Application                                   $application,
        private readonly AccountToUserRepository      $accountToUserRepository,
        private readonly AccountToUserGroupRepository $accountToUserGroupRepository
    ) {
        parent::__construct($application);
    }

    /**
     * Return the access entries from the cache
     *
     * @param int $accountId The account's ID
     * @param int $dateEdit The account's date edit
     *
     * @return AccountCacheDto
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function getCacheForAccount(int $accountId, int $dateEdit): AccountCacheDto
    {
        // Compared for being the same, and never with this server's clock: the edit date is the
        // database's, and with the two in different time zones an edit looked hours older than the
        // entry it had to replace.
        $cache = $this->context->getAccountsCache();

        $cacheMiss = $cache === null
                     || !isset($cache[$accountId])
                     || $cache[$accountId]->getTime() !== $dateEdit;

        if ($cacheMiss) {
            $cache[$accountId] = new AccountCacheDto(
                $accountId,
                $this->accountToUserRepository->getUsersByAccountId($accountId)->getDataAsArray(),
                $this->accountToUserGroupRepository->getUserGroupsByAccountId($accountId)->getDataAsArray(),
                $dateEdit
            );

            $this->context->setAccountsCache($cache);
        }

        return $cache[$accountId];
    }

    /**
     * @inheritDoc
     * @throws ConstraintException
     * @throws QueryException
     */
    public function warmUpFor(array $dateEditByAccountId): void
    {
        $cache = $this->context->getAccountsCache() ?? [];

        $missing = array_keys(
            array_filter(
                $dateEditByAccountId,
                static fn(int $dateEdit, int $accountId) => !isset($cache[$accountId])
                                                            || $cache[$accountId]->getTime() !== $dateEdit,
                ARRAY_FILTER_USE_BOTH
            )
        );

        if (empty($missing)) {
            return;
        }

        $users = self::groupByAccount($this->accountToUserRepository->getUsersByAccountIds($missing));
        $userGroups = self::groupByAccount($this->accountToUserGroupRepository->getUserGroupsByAccountIds($missing));

        foreach ($missing as $accountId) {
            $cache[$accountId] = new AccountCacheDto(
                $accountId,
                $users[$accountId] ?? [],
                $userGroups[$accountId] ?? [],
                $dateEditByAccountId[$accountId]
            );
        }

        $this->context->setAccountsCache($cache);
    }

    /**
     * @param QueryResult<AccountPermissionItem> $result
     * @return array<int, AccountPermissionItem[]>
     */
    private static function groupByAccount(QueryResult $result): array
    {
        $byAccount = [];

        foreach ($result->getDataAsArray() as $row) {
            // The row keeps accountId in its outer bag; read it as an array rather than through
            // __get(), which is dynamic-property access as far as static analysis is concerned.
            $columns = $row->toArray(includeOuter: true);

            $byAccount[(int)$columns['accountId']][] = $row;
        }

        return $byAccount;
    }
}
