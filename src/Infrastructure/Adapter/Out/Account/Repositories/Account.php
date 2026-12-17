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

namespace SP\Infrastructure\Adapter\Out\Account\Repositories;

use SP\Infrastructure\Database\MysqlQueryFactory;
use SP\Domain\Account\Adapters\AccountPassItemWithIdAndName as AccountPassItemWithIdAndNameModel;
use SP\Domain\Account\Dtos\EncryptedPassword;
use SP\Domain\Account\Models\Account as AccountModel;
use SP\Domain\Account\Models\AccountSearchView as AccountSearchViewModel;
use SP\Domain\Account\Models\AccountView as AccountViewModel;
use SP\Domain\Account\Ports\AccountFilterBuilder;
use SP\Domain\Account\Ports\AccountRepository;
use SP\Domain\Client\Models\Client as ClientModel;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Infrastructure\Adapter\Out\Common\Repositories\BaseRepository;
use SP\Infrastructure\Adapter\Out\Common\Repositories\RepositoryItemTrait;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class Account
 */
final class Account extends BaseRepository implements AccountRepository
{
    use RepositoryItemTrait;

    public function __construct(
        DatabaseInterface                     $database,
        Context $session,
        MysqlQueryFactory                     $queryFactory,
        EventDispatcherInterface              $eventDispatcher,
        private readonly AccountFilterBuilder $accountFilterUser
    ) {
        parent::__construct($database, $session, $eventDispatcher, $queryFactory);
    }

    /**
     * Return the total number of accounts
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getTotalNumAccounts(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(['SUM(n) AS num'])
            ->fromSubSelect('SELECT COUNT(*) AS n FROM Account UNION ALL SELECT COUNT(*) AS n FROM AccountHistory', 'a');

        return $this->db->runQuery(QueryData::build($query));
    }

    /**
     * @param int $accountId
     *
     * @return QueryResult<AccountPassItemWithIdAndNameModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getPasswordForId(int $accountId): QueryResult
    {
        $query = $this->accountFilterUser
            ->buildFilter()
            ->cols([
                       'Account.id',
                       'Account.name',
                       'Account.login',
                       'Account.pass',
                       'Account.key',
                       'Account.parentId',
                   ])
            ->where('Account.id = :id')
            ->bindValues(['id' => $accountId])
            ->limit(1);

        return $this->db->runQuery(QueryData::build($query)->setMapClassName(AccountPassItemWithIdAndNameModel::class));
    }

    /**
     * @param int $id A history entry's own id, not the account's
     *
     * @return QueryResult<AccountPassItemWithIdAndNameModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getPasswordHistoryForId(int $id): QueryResult
    {
        $query = $this->accountFilterUser
            ->buildFilterHistory()
            ->cols([
                       'AccountHistory.id',
                       'AccountHistory.name',
                       'AccountHistory.login',
                       'AccountHistory.pass',
                       'AccountHistory.key',
                       'AccountHistory.parentId',
                       'AccountHistory.mPassHash',
                   ])
            // The callers pass the id of one history entry — that is what the view's history
            // select is keyed by. Filtering on accountId instead matched every entry of an
            // account, and QueryResult::getData() only returns a row when exactly one matched.
            ->where('AccountHistory.id = :id')
            ->bindValues(['id' => $id]);

        return $this->db->runQuery(QueryData::build($query)->setMapClassName(AccountPassItemWithIdAndNameModel::class));
    }

    /**
     * Increments the password view counter of an account in the database
     *
     * @param int $accountId
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function incrementDecryptCounter(int $accountId): QueryResult
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(AccountModel::TABLE)
            ->set('countDecrypt', '(countDecrypt + 1)')
            ->where('id = :id')
            ->bindValues(['id' => $accountId]);

        return $this->db->runQuery(QueryData::build($query));
    }

    /**
     * Creates a new account in the database
     *
     * @param AccountModel $account
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function create(AccountModel $account): QueryResult
    {
        $query = $this->queryFactory
            ->newInsert()
            ->into(AccountModel::TABLE)
            ->cols($account->toArray(null, ['countDecrypt', 'countView', 'dateAdd', 'dateEdit', 'id', 'passDate']))
            ->set('dateAdd', 'NOW()')
            ->set('passDate', 'UNIX_TIMESTAMP()');

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while creating the account'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Create an account from deleted
     *
     * @param AccountModel $account
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function createRemoved(AccountModel $account): QueryResult
    {
        $query = $this->queryFactory
            ->newInsert()
            ->into(AccountModel::TABLE)
            ->cols($account->toArray(null, ['id']));

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while creating the account'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Updates the password of an account in the database.
     *
     * @param int $accountId
     * @param AccountModel $account
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function editPassword(int $accountId, AccountModel $account): QueryResult
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(AccountModel::TABLE)
            ->cols($account->toArray(['pass', 'key', 'userEditId', 'passDateChange']))
            ->set('dateEdit', 'NOW()')
            ->set('passDate', 'UNIX_TIMESTAMP()')
            ->where('id = :id')
            ->bindValues(['id' => $accountId]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the password'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Updates the password of an account in the database.
     *
     * @param int $accountId
     * @param EncryptedPassword $encryptedPassword
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function updatePassword(int $accountId, EncryptedPassword $encryptedPassword): QueryResult
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(AccountModel::TABLE)
            ->cols(['pass' => $encryptedPassword->getPass(), 'key' => $encryptedPassword->getKey()])
            ->where('id = :id')
            ->bindValues(['id' => $accountId]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the password'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Restore an account from history.
     *
     * @param int $accountId
     * @param AccountModel $account
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function restoreModified(
        int          $accountId,
        AccountModel $account,
        bool         $changeOwner,
        bool         $changeUserGroup
    ): QueryResult {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(AccountModel::TABLE)
            ->cols(
                $account->toArray(
                    null,
                    [
                        'passDate',
                        'dateAdd',
                        'countDecrypt',
                        'countView',
                        'dateEdit',
                        // Excluded here for the same reason update() excludes them: who owns an
                        // account and which group it belongs to is not an ordinary field. They are
                        // written back only when the caller is allowed to change them.
                        'userGroupId',
                        'userId',
                        'id',
                    ]
                )
            )
            ->set('dateEdit', 'NOW()')
            ->where('id = :id')
            ->bindValues(['id' => $accountId]);

        // The date goes with the password. One kept without it leaves the date there is.
        if ($account->getPassDate() !== null) {
            $query->col('passDate', $account->getPassDate());
        }

        if ($changeUserGroup) {
            $query->col('userGroupId', $account->getUserGroupId());
        }

        if ($changeOwner) {
            $query->col('userId', $account->getUserId());
        }

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error on restoring the account'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Deletes the data of an account in the database.
     *
     * @param int $accountId
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function delete(int $accountId): QueryResult
    {
        $query = $this->queryFactory
            ->newDelete()
            ->from(AccountModel::TABLE)
            ->where('id = :id')
            ->bindValues(['id' => $accountId]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while deleting the account'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Updates an item
     *
     * @param int $accountId
     * @param AccountModel $account
     * @param bool $changeOwner
     * @param bool $changeUserGroup
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function update(int $accountId, AccountModel $account, bool $changeOwner, bool $changeUserGroup): QueryResult
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(AccountModel::TABLE)
            ->where('id = :id')
            ->cols(
                $account->toArray(
                    null,
                    [
                        'passDate',
                        'dateAdd',
                        'key',
                        'pass',
                        'countDecrypt',
                        'countView',
                        'dateEdit',
                        'userGroupId',
                        'userId',
                        'id',
                    ]
                )
            )
            ->set('dateEdit', 'NOW()')
            ->bindValues(['id' => $accountId]);

        if ($changeUserGroup) {
            $query->col('userGroupId', $account->getUserGroupId());
        }

        if ($changeOwner) {
            $query->col('userId', $account->getUserId());
        }

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the account'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Updates an item for bulk action
     *
     * @param int $accountId
     * @param AccountModel $account
     * @param bool $changeOwner
     * @param bool $changeUserGroup
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function updateBulk(
        int          $accountId,
        AccountModel $account,
        bool         $changeOwner,
        bool         $changeUserGroup
    ): QueryResult {
        $optional = ['clientId', 'categoryId', 'passDateChange'];

        if ($changeOwner) {
            $optional[] = 'userId';
        }

        if ($changeUserGroup) {
            $optional[] = 'userGroupId';
        }

        $cols = array_filter($account->toArray($optional), static fn($value) => $value !== null);

        if (empty($cols)) {
            return new QueryResult([]);
        }

        $query = $this->queryFactory
            ->newUpdate()
            ->table(AccountModel::TABLE)
            ->cols(
                array_merge(
                    $cols,
                    ['userEditId' => $account->getUserEditId(),]
                )
            )
            ->set('dateEdit', 'NOW()')
            ->where('id = :id')
            ->bindValues(['id' => $accountId]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the account'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns the item for given id with referential data
     *
     * @param int $accountId
     *
     * @return QueryResult<AccountViewModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getByIdEnriched(int $accountId): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(AccountViewModel::TABLE)
            ->cols(AccountViewModel::getCols())
            ->where('id = :id')
            ->bindValues(['id' => $accountId])
            ->limit(1);

        $queryData = QueryData::buildWithMapper($query, AccountViewModel::class)
                              ->setOnErrorMessage(__u('Error while retrieving account\'s data'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns the item for given id
     *
     * @param int $accountId
     *
     * @return QueryResult<AccountModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getById(int $accountId): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(AccountModel::TABLE)
            ->cols(AccountModel::getColsWithPreffix(AccountModel::TABLE))
            ->where('id = :id')
            ->bindValues(['id' => $accountId])
            ->limit(1);

        $queryData = QueryData::buildWithMapper($query, AccountModel::class)
                              ->setOnErrorMessage(__u('Error while retrieving account\'s data'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns all the items
     *
     * @return QueryResult<AccountModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAll(): QueryResult
    {
        // pass/key are included deliberately: this feeds AccountService::getAllBasic(), whose only
        // consumer is the XML export, and syspass.xsd types both of those elements as NonEmptyString.
        // Excluding them exported every account without its password and failed schema validation.
        // Table-qualified so Aura quotes the columns: bare `key` is a reserved word.
        $query = $this->queryFactory
            ->newSelect()
            ->from(AccountModel::TABLE)
            ->cols(AccountModel::getColsWithPreffix(AccountModel::TABLE));

        return $this->db->runQuery(QueryData::buildWithMapper($query, AccountModel::class));
    }

    /**
     * Deletes all the items for given ids
     *
     * @param int[] $accountsId
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function deleteByIdBatch(array $accountsId): QueryResult
    {
        if (empty($accountsId)) {
            return new QueryResult([]);
        }

        $query = $this->queryFactory
            ->newDelete()
            ->from(AccountModel::TABLE)
            ->where('id IN (:ids)', ['ids' => $accountsId]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while deleting the accounts'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     *
     * @return QueryResult<AccountSearchViewModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(AccountSearchViewModel::TABLE)
            ->cols(AccountSearchViewModel::getCols())
            ->orderBy(['name ASC', 'clientName ASC', 'id'])
            ->limit($itemSearchData->getLimitCount())
            ->offset($itemSearchData->getLimitStart());

        // The account manager's grid is deliberately not scoped to what the viewer may read — that
        // is what managing accounts means, and it is pinned by a test. The private flag is not part
        // of that: it withholds an account from everybody but its owner, admins included, wherever
        // else it is reached. This applies that one rule and nothing else. The columns come from a
        // view, so they are unqualified here.
        $this->accountFilterUser->buildFilterPrivate($query, '');

        if ($itemSearchData->hasSearchString()) {
            // One condition, in its own parentheses. Chained with orWhere() each of them stood on its
            // own beside the private rule above, so any search listed the private accounts of others
            // whose client, category, owner or group matched it.
            $query->where(
                '(name LIKE :name OR clientName LIKE :clientName OR categoryName LIKE :categoryName '
                . 'OR userName LIKE :userName OR userGroupName LIKE :userGroupName)'
            );

            $search = $itemSearchData->getSearchPattern();

            $query->bindValues([
                                   'name' => $search,
                                   'clientName' => $search,
                                   'categoryName' => $search,
                                   'userName' => $search,
                                   'userGroupName' => $search,
                               ]);
        }

        return $this->db->runQuery(QueryData::buildWithMapper($query, AccountSearchViewModel::class), true);
    }

    /**
     * Increments the visit counter of an account in the database
     *
     * @param int $accountId
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function incrementViewCounter(int $accountId): QueryResult
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(AccountModel::TABLE)
            ->set('countView', '(countView + 1)')
            ->where('id = :id')
            ->bindValues(['id' => $accountId]);

        return $this->db->runQuery(QueryData::build($query));
    }

    /**
     * Get the data of an account.
     *
     * @param int $accountId
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getDataForLink(int $accountId): QueryResult
    {
        // The row is serialized into the public link's vault and rebuilt as an AccountViewDto,
        // whose constructor parameters are non-nullable — and Dto::fromArray() passes
        // `$properties[$name] ?? null` for every one of them, so a column that isn't selected
        // arrives as null rather than falling back to a default. Selecting the account view
        // (which already resolves the client/category/user/group names) keeps this projection in
        // step with what that DTO requires; only pass/key have to come from Account itself.
        // Scoped to what the current user may read, the same way getPasswordForId() is. Minting a
        // public link is a read of the account — the link is a copy of it that anybody holding the
        // URL opens without signing in — and the account is named by an id the caller supplies. A
        // user allowed to publish links for their own accounts could otherwise name any account in
        // the installation and publish its password.
        //
        // Only create() and refresh() reach this, both with a signed-in user. Following a link
        // reads the stored vault, not the account, so nothing here narrows what a link already
        // issued can show.
        $query = $this->accountFilterUser
            ->buildFilter()
            ->cols(
                array_merge(
                    AccountViewModel::getColsWithPreffix(AccountViewModel::TABLE),
                    ['Account.pass', 'Account.key']
                )
            )
            ->join('INNER', AccountViewModel::TABLE, 'account_data_v.id = Account.id')
            ->where('account_data_v.id = :id')
            ->bindValues(['id' => $accountId]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while retrieving account\'s data'));

        return $this->db->runQuery($queryData);
    }

    /**
     * The enriched account, but only when the signed-in user could have found it by searching.
     *
     * `getByIdEnriched()` above applies no filter, on purpose: most of its callers pair it with an
     * explicit per-account ACL check. The "request modification" flow has neither, and cannot use
     * the usual check either — asking about an account you can see listed and cannot open is what
     * that feature is *for*, and under global search that is an account you have no relationship
     * with. So the bound is the search filter itself, which is what decides listability, and which
     * withholds a private account from everybody, administrators included.
     *
     * The view is aliased to `Account` because that is the name `AccountFilter` qualifies its
     * conditions with, and `account_data_v` exposes every column they read — `id`, `userId`,
     * `userGroupId`, `isPrivate`, `isPrivateGroup`.
     *
     * @param int $accountId
     *
     * @return QueryResult<AccountViewModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getByIdEnrichedForUser(int $accountId): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(sprintf('%s AS Account', AccountViewModel::TABLE))
            ->cols(AccountViewModel::getCols())
            ->where('Account.id = :id')
            ->bindValues(['id' => $accountId])
            ->limit(1);

        $queryData = QueryData::buildWithMapper($this->accountFilterUser->buildFilter(false, $query), AccountViewModel::class)
                              ->setOnErrorMessage(__u('Error while retrieving account\'s data'));

        return $this->db->runQuery($queryData);
    }

    /**
     * @param int|null $accountId
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getForUser(?int $accountId = null): QueryResult
    {
        $query = $this->accountFilterUser
            ->buildFilter()
            ->cols([
                       'Account.id',
                       'Account.name',
                       'Client.name AS clientName',
                   ])
            ->join('INNER', 'Client', 'Account.clientId = Client.id')
            ->orderBy(['Account.name ASC']);

        // For a new account as well: the password of a linked account is the one of its parent, and only
        // one level is followed.
        $query->where('(Account.parentId = 0 OR Account.parentId IS NULL)');

        if ($accountId) {
            $query
                ->where('Account.id <> :id')
                ->bindValues(['id' => $accountId]);
        }

        return $this->db->runQuery(QueryData::build($query));
    }

    /**
     * @param int $accountId
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getLinked(int $accountId): QueryResult
    {
        $query = $this->accountFilterUser
            ->buildFilter()
            ->cols([
                       'Account.id',
                       'Account.name',
                       'Client.name AS clientName',
                   ])
            ->join('INNER', ClientModel::TABLE, 'Account.clientId = Client.id')
            ->where('Account.parentId = :parentId')
            ->bindValues(['parentId' => $accountId])
            ->orderBy(['Account.name ASC']);

        return $this->db->runQuery(QueryData::build($query));
    }

    /**
     * Get the password-related data of all accounts.
     *
     * @return QueryResult<AccountModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAccountsPassData(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(AccountModel::TABLE)
            ->cols([
                       'id',
                       'name',
                       'pass',
                       // Table-qualified so Aura quotes it: bare `key` is a reserved word
                       'Account.key',
                   ])
            ->where('BIT_LENGTH(pass) > 0');

        return $this->db->runQuery(QueryData::buildWithMapper($query, AccountModel::class));
    }
}
