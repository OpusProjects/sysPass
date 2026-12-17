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
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\Account\Ports\AccountFilterBuilder;
use SP\Domain\Account\Dtos\AccountHistoryCreateDto;
use SP\Domain\Account\Dtos\EncryptedPassword;
use SP\Domain\Account\Models\Account as AccountModel;
use SP\Domain\Account\Models\AccountHistory as AccountHistoryModel;
use SP\Domain\Account\Models\AccountHistoryView;
use SP\Domain\Account\Ports\AccountHistoryRepository;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Infrastructure\Adapter\Out\Common\Repositories\BaseRepository;
use SP\Infrastructure\Adapter\Out\Common\Repositories\RepositoryItemTrait;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class AccountHistory
 */
final class AccountHistory extends BaseRepository implements AccountHistoryRepository
{
    use RepositoryItemTrait;

    public function __construct(
        DatabaseInterface                     $database,
        Context                               $session,
        EventDispatcherInterface              $eventDispatcher,
        MysqlQueryFactory                     $queryFactory,
        private readonly AccountFilterBuilder $accountFilterUser
    ) {
        parent::__construct($database, $session, $eventDispatcher, $queryFactory);
    }

    /**
     * Gets the history list of an account.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getHistoryForAccount(int $id): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(sprintf('%s AS Account', AccountHistoryModel::TABLE))
            ->cols([
                       'Account.id',
                       'Account.dateEdit',
                       'Account.dateAdd',
                       'User.login AS userAdd',
                       'UserEdit.login AS userEdit',
                   ])
            ->join('INNER', 'User as User', 'Account.userId = User.id')
            ->join('LEFT', 'User as UserEdit', 'Account.userEditId = UserEdit.id')
            ->where('Account.accountId = :id')
            ->bindValues(['id' => $id])
            ->orderBy(['Account.id DESC']);

        return $this->db->runQuery(QueryData::build($query));
    }

    /**
     * Creates a new account in the database
     *
     * @param AccountHistoryCreateDto $dto
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function create(AccountHistoryCreateDto $dto): int
    {
        $accountData = $dto->getAccount();

        $query = $this->queryFactory
            ->newInsert()
            ->into(AccountHistoryModel::TABLE)
            ->cols([
                       'accountId' => $accountData->getId(),
                       'clientId' => $accountData->getClientId(),
                       'categoryId' => $accountData->getCategoryId(),
                       'name' => $accountData->getName(),
                       'login' => $accountData->getLogin(),
                       'url' => $accountData->getUrl(),
                       'pass' => $accountData->getPass(),
                       'key' => $accountData->getKey(),
                       'notes' => $accountData->getNotes() ?? '',
                       'userId' => $accountData->getUserId(),
                       'userGroupId' => $accountData->getUserGroupId(),
                       'userEditId' => $accountData->getUserEditId(),
                       'isPrivate' => $accountData->getIsPrivate(),
                       'isPrivateGroup' => $accountData->getIsPrivateGroup(),
                       'passDate' => $accountData->getPassDate(),
                       'passDateChange' => $accountData->getPassDateChange(),
                       'parentId' => $accountData->getParentId(),
                       'countView' => $accountData->getCountView(),
                       'countDecrypt' => $accountData->getCountDecrypt(),
                       'dateAdd' => $accountData->getDateAdd(),
                       'dateEdit' => $accountData->getDateEdit(),
                       'otherUserEdit' => $accountData->getOtherUserEdit(),
                       'otherUserGroupEdit' => $accountData->getOtherUserGroupEdit(),
                       'isModify' => $dto->isModify(),
                       'isDeleted' => $dto->isDelete(),
                       'mPassHash' => $dto->getMasterPassHash(),
                   ]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating history'));

        return $this->db->runQuery($queryData)->getLastId();
    }

    /**
     * Deletes the data of an account in the database.
     *
     * @param int $id
     *
     * @return bool
     * @throws ConstraintException
     * @throws QueryException
     */
    public function delete(int $id): bool
    {
        $query = $this->queryFactory
            ->newDelete()
            ->from(AccountHistoryModel::TABLE)
            ->where('id = :id')
            ->bindValues(['id' => $id]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while deleting the account'));

        return $this->db->runQuery($queryData)->getAffectedNumRows() === 1;
    }

    /**
     * Returns the item for given id
     *
     * @param int $id
     *
     * @return QueryResult<AccountHistoryView>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getById(int $id): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(AccountHistoryModel::TABLE)
            ->cols(AccountHistoryModel::getColsWithPreffix(AccountHistoryModel::TABLE))
            ->cols([
                       'UserOwner.name AS userName',
                       'UserGroup.name AS userGroupName',
                       'UserEdit.name AS userEditName',
                       'UserEdit.login AS userEditLogin',
                   ])
            // The owner and the group by name, as the detail view shows them — a history row
            // stores only their ids. LEFT, unlike account_data_v's inner joins for the same two:
            // a history entry outlives the user and the group it names, and an entry whose owner
            // has since been deleted must still be viewable rather than vanish from the query.
            ->join('LEFT', 'User AS UserOwner', 'AccountHistory.userId = UserOwner.id')
            ->join('LEFT', 'UserGroup', 'AccountHistory.userGroupId = UserGroup.id')
            ->join('LEFT', 'User AS UserEdit', 'AccountHistory.userEditId = UserEdit.id')
            ->where('AccountHistory.id = :id')
            ->bindValues(['id' => $id])
            ->limit(1);

        $queryData = QueryData::build($query)
                              ->setMapClassName(AccountHistoryView::class)
                              ->setOnErrorMessage(__u('Error while retrieving account\'s data'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns all the items
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAll(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(sprintf('%s AS Account', AccountHistoryModel::TABLE))
            ->cols([
                       'Account.id',
                       'Account.accountId',
                       'Account.name',
                       'Account.categoryId',
                       'Account.userId',
                       'Account.clientId',
                       'Account.userGroupId',
                       'Account.userEditId',
                       'Account.login',
                       'Account.url',
                       'Account.notes',
                       'Account.countView',
                       'Account.countDecrypt',
                       'Account.dateAdd',
                       'Account.dateEdit',
                       'Account.otherUserEdit',
                       'Account.otherUserGroupEdit',
                       'Account.isPrivate',
                       'Account.isPrivateGroup',
                       'Account.passDate',
                       'Account.passDateChange',
                       'Account.parentId',
                       'Account.isModify',
                       'Account.isDeleted',
                       'Category.name AS categoryName',
                       'User.name AS userName',
                       'Client.name AS clientName',
                       'UserGroup.name AS userGroupName',
                       'UserEdit.name AS userEditName',
                       'UserEdit.login AS userEditLogin',
                   ])
            ->join('INNER', 'Category', 'Account.categoryId = Category.id')
            ->join('INNER', 'Client', 'Account.clientId = Client.id')
            ->join('INNER', 'UserGroup', 'Account.userGroupId = UserGroup.id')
            ->join('INNER', 'User', 'Account.userId = User.id')
            ->join('LEFT', 'User AS UserEdit', 'Account.userEditId = UserEdit.id')
            ->orderBy(['Account.id DESC']);

        return $this->db->runQuery(QueryData::build($query));
    }

    /**
     * Deletes all the items for given ids
     *
     * @param int[] $ids
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function deleteByIdBatch(array $ids): int
    {
        if (empty($ids)) {
            return 0;
        }

        $query = $this->queryFactory
            ->newDelete()
            ->from(AccountHistoryModel::TABLE)
            ->where('id IN (:ids)', ['ids' => $ids]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while deleting the accounts'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Deletes all the items for given accounts id
     *
     * @param int[] $ids
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function deleteByAccountIdBatch(array $ids): int
    {
        if (empty($ids)) {
            return 0;
        }

        $query = $this->queryFactory
            ->newDelete()
            ->from(AccountHistoryModel::TABLE)
            ->where('accountId IN (:accountIds)', ['accountIds' => $ids]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while deleting the accounts'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(sprintf('%s AS Account', AccountHistoryModel::TABLE))
            ->cols([
                       'Account.id',
                       'Account.name',
                       'Client.name AS clientName',
                       'Category.name AS categoryName',
                       'Account.isModify',
                       'Account.isDeleted',
                       'IFNULL(Account.dateEdit,Account.dateAdd) as date',
                   ])
            ->join('INNER', 'Category', 'Account.categoryId = Category.id')
            ->join('INNER', 'Client', 'Account.clientId = Client.id')
            ->orderBy(['date DESC', 'clientName ASC', 'Account.id DESC'])
            ->limit($itemSearchData->getLimitCount())
            ->offset($itemSearchData->getLimitStart());

        // The same rule as in the list of accounts: an old version says as much as the account does.
        $this->accountFilterUser->buildFilterPrivate($query);

        if (!empty($itemSearchData->getSearchString())) {
            $query
                // In one condition, so that it narrows what the rule above leaves.
                ->where('(Account.name LIKE :name OR Client.name LIKE :clientName)');

            $search = '%' . $itemSearchData->getSearchString() . '%';

            $query->bindValues([
                                   'name' => $search,
                                   'clientName' => $search,
                               ]);
        }

        return $this->db->runQuery(QueryData::build($query), true);
    }

    /**
     * Get the password-related data of all accounts.
     *
     * @return QueryResult<AccountHistoryModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAccountsPassData(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(AccountHistoryModel::TABLE)
            ->cols(
                [
                    'id',
                    'name',
                    'pass',
                    // Table-qualified so Aura quotes it: bare `key` is a reserved word
                    'AccountHistory.key',
                    'mPassHash',
                ]
            )
            ->where('BIT_LENGTH(pass) > 0')
            ->orderBy(['id ASC']);

        return $this->db->runQuery(QueryData::buildWithMapper($query, AccountHistoryModel::class));
    }

    /**
     * Updates the password of an account in the database.
     *
     * @param int $accountId
     * @param EncryptedPassword $encryptedPassword
     *
     * @return bool
     * @throws ConstraintException
     * @throws QueryException
     */
    public function updatePassword(int $accountId, EncryptedPassword $encryptedPassword): bool
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(AccountHistoryModel::TABLE)
            ->cols([
                       'pass' => $encryptedPassword->getPass(),
                       'key' => $encryptedPassword->getKey(),
                       'mPassHash' => $encryptedPassword->getHash(),
                   ])
            ->where('id = :id')
            ->bindValues(['id' => $accountId]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the password'));

        return $this->db->runQuery($queryData)->getAffectedNumRows() === 1;
    }
}
