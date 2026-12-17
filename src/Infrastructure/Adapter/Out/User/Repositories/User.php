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

namespace SP\Infrastructure\Adapter\Out\User\Repositories;

use Exception;
use JsonException;
use SP\Domain\Account\Models\Account as AccountModel;
use SP\Domain\Account\Models\AccountHistory as AccountHistoryModel;
use SP\Domain\Account\Models\AccountToUser as AccountToUserModel;
use SP\Domain\Account\Models\PublicLink as PublicLinkModel;
use SP\Domain\Client\Models\Client as ClientModel;
use SP\Domain\Notification\Models\Notification as NotificationModel;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\User\Models\User as UserModel;
use SP\Domain\User\Models\UserGroup as UserGroupModel;
use SP\Domain\User\Models\UserList as UserListModel;
use SP\Domain\User\Models\UserPreferences;
use SP\Domain\User\Models\UserProfile as UserProfileModel;
use SP\Domain\User\Models\UserToUserGroup as UserToUserGroupModel;
use SP\Domain\User\Ports\UserRepository;
use SP\Infrastructure\Adapter\Out\Common\Repositories\BaseRepository;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class User
 *
 * @implements UserRepository<UserModel>
 */
final class User extends BaseRepository implements UserRepository
{
    /**
     * Updates an item
     *
     * @param UserModel $user
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     * @throws DuplicatedItemException
     */
    public function update(UserModel $user): int
    {
        if ($this->checkDuplicatedOnUpdate($user)) {
            throw DuplicatedItemException::error(__u('Duplicated user login/email'));
        }

        $cols = array_filter(
            $user->toArray(null, ['id', 'hashSalt', 'lastUpdate']),
            static fn($v) => $v !== null
        );

        $query = $this->queryFactory
            ->newUpdate()
            ->table(UserModel::TABLE)
            ->cols($cols)
            ->set('lastUpdate', 'NOW()')
            ->where('id = :id', ['id' => $user->getId()])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the user'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Checks whether the item is duplicated on updating
     *
     * @param UserModel $user
     *
     * @return bool
     * @throws ConstraintException
     * @throws QueryException
     */
    private function checkDuplicatedOnUpdate(UserModel $user): bool
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(['id'])
            ->from(UserModel::TABLE)
            ->where('id <> :id')
            ->where(
                '(UPPER(:login) = UPPER(login)
                OR (UPPER(:ssoLogin) = UPPER(ssoLogin) AND ssoLogin IS NOT NULL AND ssoLogin <> \'\')
                OR (UPPER(:email) = UPPER(email) AND email IS NOT NULL AND email <> \'\'))'
            )
            ->bindValues(
                [
                    'id' => $user->getId(),
                    'login' => $user->getLogin(),
                    'ssoLogin' => $user->getSsoLogin(),
                    'email' => $user->getEmail(),
                ]
            );

        return $this->db->runQuery(QueryData::build($query))->getNumRows() > 0;
    }

    /**
     * @inheritDoc
     */
    public function updatePassHashById(int $id, string $hash): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(UserModel::TABLE)
            ->col('pass', $hash)
            ->where('id = :id')
            ->bindValues(['id' => $id]);

        return $this->db->runQuery(
            QueryData::build($query)->setOnErrorMessage(__u('Error while updating the password'))
        )->getAffectedNumRows();
    }

    /**
     * Updates a user's pass
     *
     * @param UserModel $user
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function updatePassById(UserModel $user): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(UserModel::TABLE)
            ->cols($user->toArray(['pass', 'isChangePass', 'isChangedPass', 'isMigrate']))
            ->set('lastUpdate', 'NOW()')
            ->set('hashSalt', "''")
            ->where('id = :id', ['id' => $user->getId()])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the password'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Deletes an item
     *
     * @param int $id
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function delete(int $id): QueryResult
    {
        $query = $this->queryFactory
            ->newDelete()
            ->from(UserModel::TABLE)
            ->where('id = :id', ['id' => $id])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while deleting the user'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns the item for given id
     *
     * @param int $id
     *
     * @return QueryResult<UserModel>
     * @throws QueryException
     * @throws ConstraintException
     * @throws Exception
     */
    public function getById(int $id): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(UserModel::getColsWithPreffix(UserModel::TABLE))
            ->from(UserModel::TABLE)
            ->innerJoin(
                UserGroupModel::TABLE,
                sprintf('%s.id = %s.userGroupId', UserGroupModel::TABLE, UserModel::TABLE)
            )
            ->where('User.id = :id')
            ->bindValues(['id' => $id])
            ->limit(1);

        return $this->db->runQuery(QueryData::buildWithMapper($query, UserModel::class));
    }

    /**
     * Deletes all the items for given ids
     *
     * @param int[] $ids
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function deleteByIdBatch(array $ids): QueryResult
    {
        if (empty($ids)) {
            return new QueryResult([]);
        }

        $query = $this->queryFactory
            ->newDelete()
            ->from(UserModel::TABLE)
            ->where('id IN (:ids)', ['ids' => $ids]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while deleting the users'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     *
     * @return QueryResult<UserListModel>
     * @throws QueryException
     * @throws ConstraintException
     * @throws Exception
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(UserModel::TABLE)
            ->innerJoin(
                UserGroupModel::TABLE,
                sprintf('%s.id = %s.userGroupId', UserGroupModel::TABLE, UserModel::TABLE)
            )
            ->innerJoin(
                UserProfileModel::TABLE,
                sprintf('%s.id = %s.userProfileId', UserProfileModel::TABLE, UserModel::TABLE)
            )
            ->cols(array_merge(
                UserModel::getColsWithPreffix(UserModel::TABLE, UserModel::CREDENTIAL_COLS),
                [
                    sprintf('%s.name AS userProfileName', UserProfileModel::TABLE),
                    sprintf('%s.name AS userGroupName', UserGroupModel::TABLE),
                ]
            ))
            ->orderBy([sprintf('%s.name', UserModel::TABLE), sprintf('%s.id', UserModel::TABLE)])
            ->limit($itemSearchData->getLimitCount())
            ->offset($itemSearchData->getLimitStart());

        if (!$this->context->getUserData()->isAdminApp) {
            $query->where(sprintf('%s.isAdminApp = 0', UserModel::TABLE));
        }

        if ($itemSearchData->hasSearchString()) {
            $query->where(sprintf('(%s.name LIKE :name OR %s.login LIKE :login)', UserModel::TABLE, UserModel::TABLE));

            $search = $itemSearchData->getSearchPattern();

            $query->bindValues(['name' => $search, 'login' => $search]);
        }

        $queryData = QueryData::build($query)->setMapClassName(UserListModel::class);

        return $this->db->runQuery($queryData, true);
    }

    /**
     * Creates an item
     *
     * @param UserModel $user
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws DuplicatedItemException
     * @throws QueryException
     */
    public function create(UserModel $user): QueryResult
    {
        if ($this->checkDuplicatedOnAdd($user)) {
            throw DuplicatedItemException::error(__u('Duplicated user login/email'));
        }

        $query = $this->queryFactory
            ->newInsert()
            ->into(UserModel::TABLE)
            // Drop null fields so NOT NULL columns with a schema default (e.g. loginCount)
            // fall back to that default instead of being explicitly set to NULL.
            ->cols(array_filter($user->toArray(null, ['id', 'hashSalt']), static fn($v) => $v !== null))
            ->set('hashSalt', "''");

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while creating the user'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Checks whether the item is duplicated on adding
     *
     * @param UserModel $user
     *
     * @return bool
     * @throws ConstraintException
     * @throws QueryException
     */
    private function checkDuplicatedOnAdd(UserModel $user): bool
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(['id'])
            ->from(UserModel::TABLE)
            ->where(
                'UPPER(:login) = UPPER(login) 
                OR (UPPER(:ssoLogin) = UPPER(ssoLogin) AND ssoLogin IS NOT NULL AND ssoLogin <> \'\')
                OR (UPPER(:email) = UPPER(email) AND email IS NOT NULL AND email <> \'\')'
            )
            ->bindValues(
                [
                    'login' => $user->getLogin(),
                    'ssoLogin' => $user->getSsoLogin(),
                    'email' => $user->getEmail(),
                ]
            );

        return $this->db->runQuery(QueryData::build($query))->getNumRows() > 0;
    }

    /**
     * @param $login string
     *
     * @return QueryResult<UserListModel>
     * @throws ConstraintException
     * @throws QueryException
     * @throws Exception
     */
    public function getByLogin(string $login): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(UserModel::getColsWithPreffix(UserModel::TABLE))
            // The session keeps it for the bar on top of every page
            ->cols([sprintf('%s.name AS userGroupName', UserGroupModel::TABLE)])
            ->from(UserModel::TABLE)
            ->innerJoin(
                UserGroupModel::TABLE,
                sprintf('%s.id = %s.userGroupId', UserGroupModel::TABLE, UserModel::TABLE)
            )
            ->where(sprintf('%s.login = :login', UserModel::TABLE))
            ->orWhere(sprintf('%s.ssoLogin = :ssoLogin', UserModel::TABLE))
            ->bindValues(['login' => $login, 'ssoLogin' => $login])
            ->limit(1);

        return $this->db->runQuery(QueryData::buildWithMapper($query, UserListModel::class));
    }

    /**
     * Returns items' basic information
     *
     * @return QueryResult<UserModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAll(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(UserModel::TABLE)
            ->cols(UserModel::getCols())
            ->orderBy(['name']);

        return $this->db->runQuery(QueryData::buildWithMapper($query, UserModel::class));
    }

    /**
     * Updates user's master password
     *
     * @param int $id
     * @param string $pass
     * @param string $key
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function updateMasterPassById(int $id, string $pass, string $key): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(UserModel::TABLE)
            ->cols(['mPass' => $pass, 'mKey' => $key])
            ->set('lastUpdateMPass', 'UNIX_TIMESTAMP()')
            ->set('isMigrate', '0')
            ->set('isChangedPass', '0')
            ->where('id = :id', ['id' => $id])
            ->limit(1);

        return $this->db->runQuery(QueryData::build($query))->getAffectedNumRows();
    }

    /**
     * Updates the user's last login in the database.
     *
     * @param $id int The user id
     *
     * @return int
     * @throws QueryException
     * @throws ConstraintException
     */
    public function updateLastLoginById(int $id): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(UserModel::TABLE)
            ->set('lastLogin', 'NOW()')
            ->set('loginCount', 'loginCount + 1')
            ->where('id = :id', ['id' => $id])
            ->limit(1);

        return $this->db->runQuery(QueryData::build($query))->getAffectedNumRows();
    }

    /**
     * @param string $login
     *
     * @return bool
     * @throws ConstraintException
     * @throws QueryException
     */
    public function checkExistsByLogin(string $login): bool
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(['id'])
            ->from(UserModel::TABLE)
            ->where('UPPER(login) = UPPER(:login)')
            ->orWhere('UPPER(ssoLogin) = UPPER(:ssoLogin)')
            ->bindValues(['login' => $login, 'ssoLogin' => $login]);

        return $this->db->runQuery(QueryData::build($query))->getNumRows() > 0;
    }

    /**
     * @param UserModel $user
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function updateOnLogin(UserModel $user): int
    {
        // What the directory does not hold stays as it was set here
        $known = array_filter(
            ['name' => $user->getName(), 'email' => $user->getEmail()],
            static fn(?string $value) => $value !== null && $value !== ''
        );

        $query = $this->queryFactory
            ->newUpdate()
            ->table(UserModel::TABLE)
            ->cols(['pass' => $user->getPass(), 'isLdap' => $user->isLdap(), ...$known])
            ->set('hashSalt', "''")
            ->set('lastLogin', 'NOW()')
            ->set('lastUpdate', 'NOW()')
            ->set('loginCount', 'loginCount + 1')
            ->where('UPPER(login) = UPPER(:login)')
            ->orWhere('UPPER(ssoLogin) = UPPER(:ssoLogin)')
            ->bindValues(['login' => $user->getLogin(), 'ssoLogin' => $user->getLogin()])
            ->limit(1);

        return $this->db->runQuery(QueryData::build($query))->getAffectedNumRows();
    }

    /**
     * Updates an user's pass
     *
     * @param int $id
     * @param UserPreferences $userPreferences
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     * @throws JsonException
     */
    public function updatePreferencesById(int $id, UserPreferences $userPreferences): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(UserModel::TABLE)
            ->cols(['preferences' => $userPreferences->toJson()])
            ->where('id = :id', ['id' => $id])
            ->limit(1);

        return $this->db->runQuery(QueryData::build($query))->getAffectedNumRows();
    }

    /**
     * Returns the email addresses of the users in a group
     *
     * @param int $groupId
     *
     * @return QueryResult<UserModel>
     * @throws ConstraintException
     * @throws QueryException
     * @throws Exception
     */
    public function getUserEmailForGroup(int $groupId): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            // A user belongs to the group by their own `userGroupId` or through UserToUserGroup, and
            // the join carries one row per membership they hold — so `User.userGroupId = :id`, being
            // true on every one of those rows, returned somebody in the group directly once for each
            // *other* group they were in. The caller mails what it is handed, so they received the
            // temporary master password once per extra membership.
            ->distinct()
            ->cols(UserModel::getColsWithPreffix(UserModel::TABLE))
            ->from(UserModel::TABLE)
            ->innerJoin(
                UserGroupModel::TABLE,
                sprintf('%s.id = %s.userGroupId', UserGroupModel::TABLE, UserModel::TABLE)
            )
            ->leftJoin(
                UserToUserGroupModel::TABLE,
                sprintf('%s.userId = %s.id', UserToUserGroupModel::TABLE, UserModel::TABLE)
            )
            ->where(sprintf('%s.email IS NOT NULL', UserModel::TABLE))
            ->where(
                sprintf(
                    '(%s.userGroupId = :userGroupId OR %s.userGroupId = :userGroupId2)',
                    UserModel::TABLE,
                    UserToUserGroupModel::TABLE
                )
            )
            ->where(sprintf('%s.isDisabled = 0', UserModel::TABLE))
            ->orderBy([sprintf('%s.login', UserModel::TABLE)])
            ->bindValues(['userGroupId' => $groupId, 'userGroupId2' => $groupId]);

        return $this->db->runQuery(QueryData::build($query)->setMapClassName(UserModel::class));
    }

    /**
     * Returns the email addresses of the users
     *
     * @return QueryResult<UserModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getUserEmail(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(UserModel::getCols())
            ->from(UserModel::TABLE)
            ->where('email IS NOT NULL')
            ->where('isDisabled = 0')
            ->orderBy(['login']);

        return $this->db->runQuery(QueryData::build($query)->setMapClassName(UserModel::class));
    }

    /**
     * @inheritDoc
     */
    public function getActiveAdminIdsForUpdate(): array
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(['id'])
            ->from(UserModel::TABLE)
            ->where('isAdminApp = 1')
            ->where('isDisabled = 0')
            ->forUpdate();

        $result = $this->db->runQuery(QueryData::build($query)->setMapClassName(Simple::class));

        return array_map(static fn(Simple $row): int => (int)$row['id'], $result->getDataAsArray());
    }

    /**
     * Which of the given ids still exist
     *
     * @param int[] $ids
     *
     * @return int[]
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getExistingIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $query = $this->queryFactory
            ->newSelect()
            ->cols(['id'])
            ->from(UserModel::TABLE)
            ->where('id IN (:ids)', ['ids' => $ids]);

        $result = $this->db->runQuery(QueryData::build($query)->setMapClassName(Simple::class));

        // Array access rather than ->id: Simple declares no properties, every read goes through
        // the model's outer-property bag, and static analysis cannot see through that.
        return array_map(static fn(Simple $row): int => (int)$row['id'], $result->getDataAsArray());
    }

    /**
     * Return the email of the given user's id
     *
     * @param array<int> $ids
     *
     * @return QueryResult<UserModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getUserEmailById(array $ids): QueryResult
    {
        if (empty($ids)) {
            return new QueryResult([]);
        }

        $query = $this->queryFactory
            ->newSelect()
            ->cols(UserModel::getCols())
            ->from(UserModel::TABLE)
            ->where('id IN (:ids)', ['ids' => $ids])
            ->where('email IS NOT NULL')
            ->where('isDisabled = 0')
            ->orderBy(['login']);

        return $this->db->runQuery(QueryData::build($query)->setMapClassName(UserModel::class));
    }

    /**
     * Returns the usage of the given user's id
     *
     * This is what the user view shows as "what would break if this user were removed", so it has
     * to cover the relations that actually stop the removal. Six foreign keys reference `User`
     * without `ON DELETE`, which is `RESTRICT`: `Account.userId` / `userEditId`,
     * `AccountHistory.userId` / `userEditId`, `Notification.userId` and `PublicLink.userId`. Two
     * of those — the account history and the notifications — were missing here, so the panel could
     * show nothing that blocks a delete while the delete was blocked all the same: having once
     * edited an account, or having a single unread notification, is enough. The administrator was
     * left with a refusal and a panel that disagreed with it.
     *
     * The account memberships and group memberships listed alongside them cascade away and do not
     * block anything; they are shown because they are still worth knowing about before removing
     * somebody.
     *
     * @param int $id
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     * @throws Exception
     */
    public function getUsageForUser(int $id): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(['Items.ref', 'Items.name', 'Items.id'])
            ->fromSubSelect(
                $this->queryFactory
                    ->newSelect()
                    ->from(AccountModel::TABLE)
                    ->innerJoin(
                        ClientModel::TABLE,
                        sprintf('%s.id = %s.clientId', ClientModel::TABLE, AccountModel::TABLE)
                    )
                    ->where(
                        sprintf(
                            '%s.userId = :userId1 OR %s.userEditId = :userEditId',
                            AccountModel::TABLE,
                            AccountModel::TABLE
                        )
                    )
                    ->cols(
                        [
                            sprintf('%s.id as id', AccountModel::TABLE),
                            sprintf(
                                'CONCAT(%s.name, "(", %s.name, ")") AS name',
                                AccountModel::TABLE,
                                ClientModel::TABLE
                            ),
                            '"Account" AS ref'
                        ]
                    )
                    ->unionAll()
                    ->from(AccountToUserModel::TABLE)
                    ->innerJoin(
                        AccountModel::TABLE,
                        sprintf('%s.id = %s.accountId', AccountModel::TABLE, AccountToUserModel::TABLE)
                    )
                    ->innerJoin(
                        ClientModel::TABLE,
                        sprintf('%s.id = %s.clientId', ClientModel::TABLE, AccountModel::TABLE)
                    )
                    ->where(sprintf('%s.userId = :userId2', AccountToUserModel::TABLE))
                    ->cols(
                        [
                            sprintf('%s.accountId as id', AccountToUserModel::TABLE),
                            sprintf(
                                'CONCAT(%s.name, "(", %s.name, ")") AS name',
                                AccountModel::TABLE,
                                ClientModel::TABLE
                            ),
                            '"Account" AS ref'
                        ]
                    )
                    ->unionAll()
                    ->from(UserToUserGroupModel::TABLE)
                    ->innerJoin(
                        UserGroupModel::TABLE,
                        sprintf(
                            '%s.id = %s.userGroupId',
                            UserGroupModel::TABLE,
                            UserToUserGroupModel::TABLE
                        )
                    )
                    ->where(sprintf('%s.userId = :userId3', UserToUserGroupModel::TABLE))
                    ->cols(
                        [
                            sprintf('%s.userGroupId AS id', UserToUserGroupModel::TABLE),
                            sprintf('%s.name AS name', UserGroupModel::TABLE),
                            '"UserGroup" AS ref'
                        ]
                    )
                    ->unionAll()
                    ->from(PublicLinkModel::TABLE)
                    ->innerJoin(
                        AccountModel::TABLE,
                        sprintf(
                            '%s.itemId = %s.id',
                            PublicLinkModel::TABLE,
                            AccountModel::TABLE
                        )
                    )
                    ->innerJoin(
                        ClientModel::TABLE,
                        sprintf('%s.id = %s.clientId', ClientModel::TABLE, AccountModel::TABLE)
                    )
                    ->where(sprintf('%s.userId = :userId4', PublicLinkModel::TABLE))
                    ->cols(
                        [
                            sprintf('%s.id AS id', PublicLinkModel::TABLE),
                            sprintf(
                                'CONCAT(%s.name, "(", %s.name, ")") AS name',
                                AccountModel::TABLE,
                                ClientModel::TABLE
                            ),
                            '"PublicLink" AS ref'
                        ]
                    )
                    // One row per account rather than per revision: the history keeps a row for
                    // every change ever made, and an account edited fifty times would otherwise
                    // fill the panel with fifty identical-looking entries. The name is taken from
                    // one of the recorded revisions, which is why it is aggregated — the account
                    // may have been renamed since, and may not exist at all any more.
                    ->unionAll()
                    ->from(AccountHistoryModel::TABLE)
                    ->innerJoin(
                        ClientModel::TABLE,
                        sprintf('%s.id = %s.clientId', ClientModel::TABLE, AccountHistoryModel::TABLE)
                    )
                    ->where(
                        sprintf(
                            '%s.userId = :userId5 OR %s.userEditId = :userEditId2',
                            AccountHistoryModel::TABLE,
                            AccountHistoryModel::TABLE
                        )
                    )
                    ->groupBy([sprintf('%s.accountId', AccountHistoryModel::TABLE)])
                    ->cols(
                        [
                            sprintf('%s.accountId as id', AccountHistoryModel::TABLE),
                            sprintf(
                                'CONCAT(MAX(%s.name), "(", MAX(%s.name), ")") AS name',
                                AccountHistoryModel::TABLE,
                                ClientModel::TABLE
                            ),
                            '"AccountHistory" AS ref'
                        ]
                    )
                    ->unionAll()
                    ->from(NotificationModel::TABLE)
                    ->where(sprintf('%s.userId = :userId6', NotificationModel::TABLE))
                    ->cols(
                        [
                            sprintf('%s.id as id', NotificationModel::TABLE),
                            sprintf('%s.component AS name', NotificationModel::TABLE),
                            '"Notification" AS ref'
                        ]
                    ),
                'Items'
            )
            ->orderBy(['Items.ref'])
            ->bindValues(
                [
                    'userId1' => $id,
                    'userEditId' => $id,
                    'userId2' => $id,
                    'userId3' => $id,
                    'userId4' => $id,
                    'userId5' => $id,
                    'userEditId2' => $id,
                    'userId6' => $id,
                ]
            );

        return $this->db->runQuery(QueryData::build($query));
    }
}
