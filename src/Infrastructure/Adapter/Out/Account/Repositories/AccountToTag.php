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

use SP\Domain\Account\Ports\AccountToTagRepository;
use SP\Domain\Common\Models\Item;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Infrastructure\Adapter\Out\Common\Repositories\BaseRepository;
use SP\Infrastructure\Adapter\Out\Common\Repositories\RepositoryItemTrait;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class AccountToTag
 */
final class AccountToTag extends BaseRepository implements AccountToTagRepository
{
    use RepositoryItemTrait;

    /**
     * Return the tags for an account
     *
     * @param int $id
     *
     * @return QueryResult<Item>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getTagsByAccountId(int $id): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols([
                       'Tag.id',
                       'Tag.name',
                   ])
            ->from('AccountToTag')
            ->join('INNER', 'Tag', 'Tag.id = AccountToTag.tagId')
            ->where('AccountToTag.accountId = :accountId')
            ->bindValues(['accountId' => $id])
            ->orderBy(['Tag.name ASC']);

        return $this->db->runQuery(QueryData::build($query)->setMapClassName(Item::class));
    }

    /**
     * Return the tags for several accounts in one query
     *
     * @param int[] $ids
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getTagsByAccountIds(array $ids): QueryResult
    {
        if (empty($ids)) {
            // An untyped empty result would widen this method's return to QueryResult<object>,
            // which is the false positive several sibling deleteByIdBatch() methods carry in the
            // baseline. Stating the row type here keeps it off the baseline instead.
            /** @var QueryResult<Simple> $empty */
            $empty = new QueryResult();

            return $empty;
        }

        $query = $this->queryFactory
            ->newSelect()
            ->cols([
                       'AccountToTag.accountId',
                       'Tag.id',
                       'Tag.name',
                   ])
            ->from('AccountToTag')
            ->join('INNER', 'Tag', 'Tag.id = AccountToTag.tagId')
            ->where('AccountToTag.accountId IN (:accountIds)', ['accountIds' => $ids])
            ->orderBy(['Tag.name ASC']);

        return $this->db->runQuery(QueryData::build($query)->setMapClassName(Simple::class));
    }

    /**
     * Remove the tags from an account
     *
     * @param int $id
     *
     * @return void
     * @throws ConstraintException
     * @throws QueryException
     */
    public function deleteByAccountId(int $id): void
    {
        $query = $this->queryFactory
            ->newDelete()
            ->from('AccountToTag')
            ->where('accountId = :accountId')
            ->bindValues([
                             'accountId' => $id,
                         ]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while removing the account\'s tags'));

        $this->db->runQuery($queryData);
    }

    /**
     * Update the tags for an account
     *
     * @param int $accountId
     * @param int[] $tags
     *
     * @return void
     * @throws ConstraintException
     * @throws QueryException
     */
    public function add(int $accountId, array $tags): void
    {
        // Repeated, as an API request may send them, the second one would be a duplicated row.
        foreach (array_unique($tags) as $tag) {
            $query = $this->queryFactory
                ->newInsert()
                ->into('AccountToTag')
                ->cols([
                           'accountId' => $accountId,
                           'tagId' => $tag,
                       ]);

            $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while adding the account\'s tags'));

            $this->db->runQuery($queryData);
        }
    }
}
