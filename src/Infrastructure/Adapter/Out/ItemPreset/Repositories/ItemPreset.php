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

namespace SP\Infrastructure\Adapter\Out\ItemPreset\Repositories;

use Exception;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\ItemPreset\Models\ItemPreset as ItemPresetModel;
use SP\Domain\ItemPreset\Ports\ItemPresetRepository;
use SP\Infrastructure\Adapter\Out\Common\Repositories\BaseRepository;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class ItemPreset
 *
 * @implements ItemPresetRepository<ItemPresetModel>
 */
class ItemPreset extends BaseRepository implements ItemPresetRepository
{
    /**
     * Creates an item
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function create(ItemPresetModel $itemPreset): QueryResult
    {
        $query = $this->queryFactory
            ->newInsert()
            ->into(ItemPresetModel::TABLE)
            ->cols($itemPreset->toArray(null, ['id', 'hash', 'score', 'userName', 'userProfileName', 'userGroupName']))
            ->col('hash', self::getHash($itemPreset));

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while creating the permission'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Updates an item
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function update(ItemPresetModel $itemPreset): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(ItemPresetModel::TABLE)
            ->cols($itemPreset->toArray(null, ['id', 'hash', 'score', 'userName', 'userProfileName', 'userGroupName']))
            ->col('hash', self::getHash($itemPreset))
            ->where('id = :id')
            ->limit(1)
            ->bindValues(
                [
                    'id' => $itemPreset->getId()
                ]
            );

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the permission'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Deletes an item
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function delete(int $id): QueryResult
    {
        $query = $this->queryFactory
            ->newDelete()
            ->from(ItemPresetModel::TABLE)
            ->where('id = :id')
            ->bindValues(['id' => $id]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while deleting the permission'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns the item for given id
     *
     * @param int $itemPresetId
     *
     * @return QueryResult<ItemPresetModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getById(int $itemPresetId): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(ItemPresetModel::TABLE)
            ->cols(ItemPresetModel::getCols(['score', 'userName', 'userProfileName', 'userGroupName']))
            ->where('id = :id')
            ->bindValues(['id' => $itemPresetId])
            ->limit(1);

        $queryData = QueryData::buildWithMapper($query, ItemPresetModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns the item for given id
     *
     * @param string $type
     * @param int $userId
     * @param int $userGroupId
     * @param int $userProfileId
     *
     * @return QueryResult<ItemPresetModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getByFilter(string $type, int $userId, int $userGroupId, int $userProfileId): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(ItemPresetModel::TABLE)
            ->cols(ItemPresetModel::getCols(['score', 'userName', 'userProfileName', 'userGroupName']))
            ->cols(
                [
                    'IF(userId IS NOT NULL, priority + 3, 
                    IF(userGroupId IS NOT NULL, priority + 2, 
                    IF(userProfileId IS NOT NULL, priority + 1, 0)))' => 'score'
                ]
            )
            ->where('type = :type')
            ->where(
                '(userId = :userId OR userGroupId = :userGroupId  OR userProfileId = :userProfileId
                        OR userGroupId IN (SELECT UserToUserGroup.userGroupId
                        FROM UserToUserGroup
                        WHERE UserToUserGroup.userId = :userId2))'
            )
            ->bindValues([
                             'type' => $type,
                             'userId' => $userId,
                             'userId2' => $userId,
                             'userGroupId' => $userGroupId,
                             'userProfileId' => $userProfileId
                         ])
            // `id` because `score DESC` alone does not decide this. Two presets tie whenever they
            // are equally specific and equally prioritised, which an ordinary configuration
            // reaches: a user in two groups, each carrying a preset of the same type at the same
            // priority, scores both at `priority + 2`. With `LIMIT 1` over a tie the database is
            // free to return either, so which password policy or which default permissions applied
            // to that user was not decided anywhere and could differ between two requests.
            //
            // Ascending, so the preset defined first wins. The direction is a choice — nothing in
            // the schema or the UI expresses one — and this is the one that leaves installations
            // where they are: asked of a tie, the database was in fact returning the lower id, so
            // defining the rule this way settles the question without quietly moving anybody's
            // effective policy to a different preset.
            // `fixed` first, because it is the stronger statement and the two are not comparable
            // on score alone. `score` is `priority + 3 / + 2 / + 1` by specificity, and priority is
            // an administrator-set 0-128, so a group preset at priority 5 outranks a user-scoped
            // one left at the default 0 — cross-scope arbitration by priority, which is what the
            // field is for.
            //
            // What that quietly did was let a *default* outrank a *rule*. Only a fixed preset is
            // read as a rule: AccountPreset::checkPasswordPreset() and checkPasswordExpiry() do
            // nothing at all unless getFixed() is 1, so a non-fixed preset winning means no policy
            // is enforced. An administrator who marked a password policy fixed for one person, and
            // separately gave that person's group a non-fixed preset carrying default values at a
            // priority above zero, got no policy for them — with nothing anywhere saying so, since
            // the losing preset is not reported, it is simply not selected.
            //
            // This changes which preset applies in that mixed case, and only in that case: between
            // two fixed presets, or two non-fixed ones, the score decides exactly as before.
            ->orderBy(['fixed DESC', 'score DESC', 'id ASC'])
            ->limit(1);

        $queryData = QueryData::buildWithMapper($query, ItemPresetModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns all the items
     *
     * @return QueryResult<ItemPresetModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAll(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(ItemPresetModel::TABLE)
            ->cols(ItemPresetModel::getCols(['score', 'userName', 'userProfileName', 'userGroupName']));

        return $this->db->runQuery(QueryData::buildWithMapper($query, ItemPresetModel::class));
    }

    /**
     * Deletes all the items for given ids
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function deleteByIdBatch(array $itemPresetIds): QueryResult
    {
        if (empty($itemPresetIds)) {
            return new QueryResult([]);
        }

        $query = $this->queryFactory
            ->newDelete()
            ->from(ItemPresetModel::TABLE)
            ->where('id IN (:ids)', ['ids' => $itemPresetIds]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while removing the permissions'));

        return $this->db->runQuery($queryData);
    }


    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     *
     * @return QueryResult<ItemPresetModel>
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws Exception
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(ItemPresetModel::TABLE)
            ->cols(ItemPresetModel::getColsWithPreffix('ItemPreset', ['score', 'userName', 'userProfileName', 'userGroupName']))
            ->cols([
                       'IF(ItemPreset.userId IS NOT NULL, ItemPreset.priority + 3,
                        IF(ItemPreset.userGroupId IS NOT NULL, ItemPreset.priority + 2,
                        IF(ItemPreset.userProfileId IS NOT NULL, ItemPreset.priority + 1, 0)))' => 'score',
                       'User.name' => 'userName',
                       'UserProfile.name' => 'userProfileName',
                       'UserGroup.name' => 'userGroupName'
                   ])
            ->leftJoin('User', 'ItemPreset.userId = User.id ')
            ->leftJoin('UserProfile', 'ItemPreset.userProfileId = UserProfile.id')
            ->leftJoin('UserGroup', 'ItemPreset.userGroupId = UserGroup.id')
            ->orderBy(['ItemPreset.type', 'score DESC', 'ItemPreset.id'])
            ->limit($itemSearchData->getLimitCount())
            ->offset($itemSearchData->getLimitStart());

        if ($itemSearchData->hasSearchString()) {
            $query->where(
                'ItemPreset.type  LIKE :type 
                OR User.name LIKE :userName 
                OR UserProfile.name LIKE :userProfileName 
                OR UserGroup.name LIKE :userGroupName'
            );

            $search = $itemSearchData->getSearchPattern();

            $query->bindValues(
                [
                    'type' => $search,
                    'userName' => $search,
                    'userProfileName' => $search,
                    'userGroupName' => $search
                ]
            );
        }

        $queryData = QueryData::build($query)->setMapClassName(ItemPresetModel::class);

        return $this->db->runQuery($queryData, true);
    }

    /**
     * What makes a preset the same as another: what it is for, who it is for and its priority.
     *
     * The parts are kept apart. Without it, the profile 1 with priority 10 and the profile 11 with
     * priority 0 were the same one, and the second was refused as a duplicate.
     *
     * schemas/40026121704.sql does the same for the ones that were already there.
     */
    private static function getHash(ItemPresetModel $itemPreset): string
    {
        return sha1(
            implode(
                '|',
                [
                    $itemPreset->getType() ?? '',
                    (int)$itemPreset->getUserId(),
                    (int)$itemPreset->getUserGroupId(),
                    (int)$itemPreset->getUserProfileId(),
                    (int)$itemPreset->getPriority(),
                ]
            )
        );
    }
}
