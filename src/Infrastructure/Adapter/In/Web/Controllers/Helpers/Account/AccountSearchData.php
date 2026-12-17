<?php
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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\Account;

use SP\Domain\Account\Adapters\AccountSearchItem;
use SP\Domain\Account\Dtos\AccountAclDto;
use SP\Domain\Account\Models\AccountSearchView;
use SP\Application\Account\Ports\AccountAclService;
use SP\Application\Account\Ports\AccountCacheService;
use SP\Application\Account\Ports\AccountToFavoriteService;
use SP\Domain\Account\Ports\AccountToTagRepository;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Storage\Ports\FileCacheService;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Domain\Common\Models\Item;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\FileException;

use function SP\logger;
use function SP\processException;

/**
 * Class AccountSearchData
 */
final class AccountSearchData
{
    private const COLORS             = [
        '2196F3',
        '03A9F4',
        '00BCD4',
        '009688',
        '4CAF50',
        '8BC34A',
        'CDDC39',
        'FFC107',
        '795548',
        '607D8B',
        '9E9E9E',
        'FF5722',
        'F44336',
        'E91E63',
        '9C27B0',
        '673AB7',
        '3F51B5',
    ];
    private const TEXT_LENGTH_CARDS  = 40;
    private const TEXT_LENGTH_NORMAL = 60;
    /**
     * @var array<int, string>|null
     */
    private ?array $accountColor = null;

    public function __construct(
        private readonly Context             $context,
        private readonly AccountAclService        $accountAclService,
        private readonly AccountToTagRepository   $accountToTagRepository,
        private readonly AccountToFavoriteService $accountToFavoriteService,
        private readonly AccountCacheService      $accountCacheService,
        private readonly FileCacheService         $fileCache,
        private readonly ConfigDataInterface $configData,
        private readonly UriContextInterface $uriContext,
    ) {
        $this->loadColors();
    }

    /**
     * Load colors from cache
     */
    private function loadColors(): void
    {
        try {
            $this->accountColor = $this->fileCache->load();

            logger('Loaded accounts color cache');
        } catch (SPException $e) {
            processException($e);
        }
    }

    /**
     * @param QueryResult<AccountSearchView> $queryResult
     *
     * @return QueryResult<AccountSearchItem>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function buildFrom(QueryResult $queryResult): QueryResult
    {
        $maxTextLength = $this->configData->isResultsAsCards() ? self::TEXT_LENGTH_CARDS : self::TEXT_LENGTH_NORMAL;
        $userPreferencesData = $this->context->getUserData()->preferences;

        $accountLinkEnabled = (null !== $userPreferencesData && $userPreferencesData->isAccountLink())
                              || $this->configData->isAccountLink();
        $userId = $this->context->getUserData()->id;
        $favorites = $userId !== null ? array_flip($this->accountToFavoriteService->getForUserId($userId)) : [];

        $tagsByAccount = $this->getTagsFor($queryResult);

        // One pass for the whole page. Each row below asks the cache for its account's users and
        // groups, and a miss is two queries — so a page of fifty accounts cost a hundred of them
        // the first time it was shown. The tags above are already fetched this way.
        $this->accountCacheService->warmUpFor($this->dateEditByAccountId($queryResult));

        return $queryResult->mutateWithCallback(
            function (AccountSearchView $accountSearchView) use (
                $maxTextLength,
                $accountLinkEnabled,
                $favorites,
                $tagsByAccount
            ): AccountSearchItem {
                $cache = $this->accountCacheService->getCacheForAccount(
                    $accountSearchView->getId(),
                    $accountSearchView->getDateEdit() !== null ? strtotime($accountSearchView->getDateEdit()) : 0
                );

                // Get the account's ACL
                $accountAcl = $this->accountAclService->getAcl(
                    AclActionsInterface::ACCOUNT_SEARCH,
                    AccountAclDto::makeFromAccountSearch(
                        $accountSearchView,
                        $cache->getUsers(),
                        $cache->getUserGroups()
                    )
                );

                $tags = $tagsByAccount[$accountSearchView->getId()] ?? [];

                $users = !$accountSearchView->getIsPrivate() ? $cache->getUsers() : null;
                $userGroups = !$accountSearchView->getIsPrivate() ? $cache->getUserGroups() : null;

                return new AccountSearchItem(
                    $accountSearchView,
                    $accountAcl,
                    $this->configData,
                    $this->uriContext,
                    $tags,
                    $maxTextLength,
                    isset($favorites[$accountSearchView->getId()]),
                    $users,
                    $userGroups,
                    $this->pickAccountColor($accountSearchView->getClientId() ?? 0),
                    $accountLinkEnabled
                );
            }
        );
    }

    /**
     * The tags of every account on the page, grouped by account id.
     *
     * Fetched in a single query rather than one per row: a listing renders one item per result,
     * and asking for each account's tags separately made the page cost a query per account.
     * Rows come back as {@see Simple} because they carry the joined accountId, and are rebuilt
     * into the {@see Item}s the search item expects.
     *
     * @param QueryResult<AccountSearchView> $queryResult
     *
     * @return array<int, Item[]>
     * @throws ConstraintException
     * @throws QueryException
     */
    private function getTagsFor(QueryResult $queryResult): array
    {
        $accountIds = array_values(
            array_filter(
                array_map(
                    static fn(AccountSearchView $account) => $account->getId(),
                    $queryResult->getDataAsArray()
                ),
                static fn(?int $id) => $id !== null
            )
        );

        $tagsByAccount = [];

        foreach ($this->accountToTagRepository->getTagsByAccountIds($accountIds)->getDataAsArray() as $row) {
            // Simple holds every column in its outer bag; read it as an array rather than through
            // __get(), which is dynamic-property access as far as static analysis is concerned.
            $tag = $row->toArray(includeOuter: true);

            $tagsByAccount[(int)$tag['accountId']][] = new Item(['id' => $tag['id'], 'name' => $tag['name']]);
        }

        return $tagsByAccount;
    }

    /**
     * @param QueryResult<AccountSearchView> $queryResult
     * @return array<int, int> account id => the edit time its cache entry must be at least as new as
     */
    private function dateEditByAccountId(QueryResult $queryResult): array
    {
        $dateEditByAccountId = [];

        foreach ($queryResult->getDataAsArray() as $account) {
            $id = $account->getId();

            if ($id !== null) {
                $dateEditByAccountId[$id] = $account->getDateEdit() !== null
                    ? (int)strtotime($account->getDateEdit())
                    : 0;
            }
        }

        return $dateEditByAccountId;
    }

    private function pickAccountColor(int $id): string
    {
        if ($this->accountColor !== null && isset($this->accountColor[$id])) {
            return $this->accountColor[$id];
        }

        // Assign a random color to each id
        $this->accountColor[$id] = '#' . self::COLORS[array_rand(self::COLORS)];

        try {
            $this->fileCache->save($this->accountColor);

            logger('Saved accounts color cache');

            return $this->accountColor[$id];
        } catch (FileException $e) {
            processException($e);

            return '';
        }
    }
}
