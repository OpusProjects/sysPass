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

use SP\Domain\Account\Models\PublicLink as PublicLinkModel;
use SP\Domain\Account\Ports\PublicLinkRepository;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Infrastructure\Adapter\Out\Common\Repositories\BaseRepository;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SP\Infrastructure\Adapter\Out\Common\Repositories\RepositoryItemTrait;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class PublicLink
 *
 * @implements PublicLinkRepository<PublicLinkModel>
 */
final class PublicLink extends BaseRepository implements PublicLinkRepository
{
    use RepositoryItemTrait;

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
            ->from('PublicLink')
            ->where('id = :id')
            ->bindValue('id', $id);

        return $this->db->runQuery(
            QueryData::build($query)->setOnErrorMessage(__u('Error while removing the link'))
        );
    }

    /**
     * Returns all the items
     *
     * @return QueryResult<PublicLinkModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAll(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols([
                       'PublicLink.id',
                       'PublicLink.itemId',
                       'PublicLink.hash',
                       'PublicLink.data',
                       'PublicLink.userId',
                       'PublicLink.typeId',
                       'PublicLink.notify',
                       'PublicLink.dateAdd',
                       'PublicLink.dateExpire',
                       'PublicLink.dateUpdate',
                       'PublicLink.countViews',
                       'PublicLink.maxCountViews',
                       'PublicLink.totalCountViews',
                       'PublicLink.useInfo',
                       'User.name AS userName',
                       'User.login AS userLogin',
                       'Account.name AS accountName',
                   ])
            ->from('PublicLink')
            ->join('INNER', 'User', 'User.id = PublicLink.userId')
            ->join('INNER', 'Account', 'Account.id = PublicLink.itemId')
            ->orderBy(['PublicLink.id']);

        return $this->db->runQuery(QueryData::build($query)->setMapClassName(PublicLinkModel::class));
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
            ->from('PublicLink')
            ->where('id IN (:ids)', ['ids' => $ids]);

        return $this->db->runQuery(QueryData::build($query))->getAffectedNumRows();
    }

    /**
     * @inheritDoc
     */
    public function deleteByAccountIds(array $accountIds): void
    {
        if (empty($accountIds)) {
            return;
        }

        $query = $this->queryFactory
            ->newDelete()
            ->from('PublicLink')
            ->where('itemId IN (:accountIds)', ['accountIds' => $accountIds]);

        $this->db->runQuery(QueryData::build($query));
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     *
     * @return QueryResult<PublicLinkModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from('PublicLink')
            ->cols([
                       'PublicLink.id',
                       'PublicLink.itemId',
                       'PublicLink.hash',
                       'PublicLink.data',
                       'PublicLink.userId',
                       'PublicLink.typeId',
                       'PublicLink.notify',
                       'PublicLink.dateAdd',
                       'PublicLink.dateExpire',
                       'PublicLink.dateUpdate',
                       'PublicLink.countViews',
                       'PublicLink.maxCountViews',
                       'PublicLink.totalCountViews',
                       'PublicLink.useInfo',
                       'User.name AS userName',
                       'User.login AS userLogin',
                       'Account.name AS accountName',
                       'Client.name AS clientName',
                   ])
            ->join('INNER', 'User', 'User.id = PublicLink.userId')
            ->join('INNER', 'Account', 'Account.id = PublicLink.itemId')
            ->join('INNER', 'Client', 'Client.id = Account.clientId')
            ->orderBy(['PublicLink.dateExpire DESC', 'PublicLink.id'])
            ->limit($itemSearchData->getLimitCount())
            ->offset($itemSearchData->getLimitStart());

        if ($itemSearchData->hasSearchString()) {
            $query->where('User.login LIKE :login')
                  ->orWhere('Account.name LIKE :accountName')
                  ->orWhere('Client.name LIKE :clientName');

            $search = $itemSearchData->getSearchPattern();

            $query->bindValues([
                                   'login' => $search,
                                   'accountName' => $search,
                                   'clientName' => $search,
                               ]);
        }

        return $this->db->runQuery(QueryData::build($query)->setMapClassName(PublicLinkModel::class), true);
    }

    /**
     * Creates an item
     *
     * @param PublicLinkModel $publicLinkData
     *
     * @return QueryResult<Simple>
     * @throws DuplicatedItemException
     * @throws QueryException
     * @throws ConstraintException
     */
    public function create(PublicLinkModel $publicLinkData): QueryResult
    {
        if ($this->checkDuplicatedOnAdd($publicLinkData->getItemId())) {
            throw new DuplicatedItemException(__u('Link already created'));
        }

        $query = $this->queryFactory
            ->newInsert()
            ->into('PublicLink')
            ->cols([
                       'itemId' => $publicLinkData->getItemId(),
                       'hash' => $publicLinkData->getHash(),
                       'data' => $publicLinkData->getData(),
                       'userId' => $publicLinkData->getUserId(),
                       'typeId' => $publicLinkData->getTypeId(),
                       'notify' => (int)$publicLinkData->isNotify(),
                       'dateExpire' => $publicLinkData->getDateExpire(),
                       'maxCountViews' => $publicLinkData->getMaxCountViews(),
                   ])
            ->set('dateAdd', 'UNIX_TIMESTAMP()');

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while creating the link'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Checks whether the item is duplicated on adding
     *
     * @param int $id
     *
     * @return bool
     * @throws ConstraintException
     * @throws QueryException
     */
    private function checkDuplicatedOnAdd(int $id): bool
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(['id'])
            ->from('PublicLink')
            ->where('itemId = :itemId')
            ->bindValue('itemId', $id);

        return $this->db->runQuery(QueryData::build($query))->getNumRows() === 1;
    }

    /**
     * Increment the view counter for a link
     *
     * @param PublicLinkModel $publicLinkData
     *
     * @return bool
     * @throws ConstraintException
     * @throws QueryException
     */
    public function addLinkView(PublicLinkModel $publicLinkData): bool
    {
        // The limit and the expiry are conditions of the update, not something checked beforehand.
        // They used to be tested in PHP against a row that had already been read, so two requests
        // arriving together on a link with one view left both passed the check and both were
        // served — a link issued for a single view handed the account out twice. Here the server
        // decides, and a link that is exhausted or expired matches no row.
        //
        // COALESCE because `countViews` is nullable: a NULL would make the comparison NULL and
        // refuse a link that has simply never been followed.
        $query = $this->queryFactory
            ->newUpdate()
            ->table('PublicLink')
            ->set('countViews', '(countViews + 1)')
            ->set('totalCountViews', '(totalCountViews + 1)')
            ->col('useInfo', $publicLinkData->getUseInfo())
            ->where('hash = :hash')
            ->where('COALESCE(countViews, 0) < maxCountViews')
            ->where('dateExpire > :now')
            ->bindValues(['hash' => $publicLinkData->getHash(), 'now' => time()]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the link'));

        return $this->db->runQuery($queryData)->getAffectedNumRows() === 1;
    }

    /**
     * Updates an item
     *
     * @param PublicLinkModel $publicLinkData
     *
     * @return bool
     * @throws ConstraintException
     * @throws QueryException
     */
    public function update(PublicLinkModel $publicLinkData): bool
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table('PublicLink')
            ->cols([
                       'itemId' => $publicLinkData->getItemId(),
                       'hash' => $publicLinkData->getHash(),
                       'data' => $publicLinkData->getData(),
                       'userId' => $publicLinkData->getUserId(),
                       'typeId' => $publicLinkData->getTypeId(),
                       'notify' => (int)$publicLinkData->isNotify(),
                       'dateExpire' => $publicLinkData->getDateExpire(),
                       'maxCountViews' => $publicLinkData->getMaxCountViews(),
                       'useInfo' => $publicLinkData->getUseInfo(),
                   ])
            ->where('id = :id')
            ->bindValues(['id' => $publicLinkData->getId()]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the link'));

        return $this->db->runQuery($queryData)->getAffectedNumRows() === 1;
    }

    /**
     * Refreshes a public link
     *
     * @param PublicLinkModel $publicLinkData
     *
     * @return bool
     * @throws SPException
     * @throws ConstraintException
     * @throws QueryException
     */
    public function refresh(PublicLinkModel $publicLinkData): bool
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table('PublicLink')
            ->cols([
                       'hash' => $publicLinkData->getHash(),
                       'data' => $publicLinkData->getData(),
                       'dateExpire' => $publicLinkData->getDateExpire(),
                       'countViews' => 0,
                       'maxCountViews' => $publicLinkData->getMaxCountViews(),
                   ])
            ->where('id = :id')
            ->bindValues(['id' => $publicLinkData->getId()]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while renewing the link'));

        return $this->db->runQuery($queryData)->getAffectedNumRows() === 1;
    }

    /**
     * Returns the item for given id
     *
     * @param int $id
     *
     * @return QueryResult<PublicLinkModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getById(int $id): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols([
                       'PublicLink.id',
                       'PublicLink.itemId',
                       'PublicLink.hash',
                       'PublicLink.data',
                       'PublicLink.userId',
                       'PublicLink.typeId',
                       'PublicLink.notify',
                       'PublicLink.dateAdd',
                       'PublicLink.dateExpire',
                       'PublicLink.dateUpdate',
                       'PublicLink.countViews',
                       'PublicLink.maxCountViews',
                       'PublicLink.totalCountViews',
                       'PublicLink.useInfo',
                       'User.name AS userName',
                       'User.login AS userLogin',
                       'Account.name AS accountName',
                   ])
            ->from('PublicLink')
            ->join('INNER', 'User', 'User.id = PublicLink.userId')
            ->join('INNER', 'Account', 'Account.id = PublicLink.itemId')
            ->where('PublicLink.id = :id')
            ->bindValue('id', $id);

        $queryData = QueryData::build($query)
                              ->setMapClassName(PublicLinkModel::class)
                              ->setOnErrorMessage(__u('Error while retrieving the link'));

        return $this->db->runQuery($queryData);
    }

    /**
     * @param $hash string
     *
     * @return QueryResult<PublicLinkModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getByHash(string $hash): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols([
                       'PublicLink.id',
                       'PublicLink.itemId',
                       'PublicLink.hash',
                       'PublicLink.data',
                       'PublicLink.userId',
                       'PublicLink.typeId',
                       'PublicLink.notify',
                       'PublicLink.dateAdd',
                       'PublicLink.dateExpire',
                       'PublicLink.dateUpdate',
                       'PublicLink.countViews',
                       'PublicLink.maxCountViews',
                       'PublicLink.totalCountViews',
                       'PublicLink.useInfo',
                       'User.name AS userName',
                       'User.login AS userLogin',
                       'Account.name AS accountName',
                   ])
            ->from('PublicLink')
            ->join('INNER', 'User', 'User.id = PublicLink.userId')
            ->join('INNER', 'Account', 'Account.id = PublicLink.itemId')
            ->where('PublicLink.hash = :hash')
            ->bindValue('hash', $hash);

        $queryData = QueryData::build($query)
                              ->setMapClassName(PublicLinkModel::class)
                              ->setOnErrorMessage(__u('Error while retrieving the link'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Return the hash associated with an item
     *
     * @param int $itemId
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getHashForItem(int $itemId): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols([
                       'id',
                       'hash',
                       'userId',
                   ])
            ->from('PublicLink')
            ->where('itemId = :itemId')
            ->bindValue('itemId', $itemId);

        return $this->db->runQuery(QueryData::build($query)->setOnErrorMessage(__u('Error while retrieving the link')));
    }
}
