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

namespace SP\Infrastructure\Adapter\Out\Plugin\Repositories;

use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Plugin\Models\Plugin as PluginModel;
use SP\Domain\Plugin\Ports\PluginRepository;
use SP\Infrastructure\Adapter\Out\Common\Repositories\BaseRepository;
use SP\Infrastructure\Adapter\Out\Common\Repositories\RepositoryItemTrait;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class Plugin
 *
 * @implements PluginRepository<PluginModel>
 */
final class Plugin extends BaseRepository implements PluginRepository
{
    use RepositoryItemTrait;

    public const TABLE = 'Plugin';

    /**
     * Creates an item
     *
     * @param PluginModel $plugin
     *
     * @return QueryResult<Simple>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function create(PluginModel $plugin): QueryResult
    {
        $query = $this->queryFactory
            ->newInsert()
            ->into(self::TABLE)
            ->cols($plugin->toArray(null, ['id']));

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while adding the plugin'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Updates an item
     *
     * @param PluginModel $plugin
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function update(PluginModel $plugin): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(self::TABLE)
            ->cols($plugin->toArray(null, ['id']))
            // `cols()` already binds `:name` for the SET clause, and the query builder refuses a
            // condition binding the same placeholder, so the condition names its own.
            ->where('name = :pluginName OR id = :id', ['pluginName' => $plugin->getName(), 'id' => $plugin->getId()])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the plugin'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Returns the enabled plugins
     *
     * @return QueryResult<PluginModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getEnabled(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(PluginModel::getCols())
            ->where('enabled = 1');

        $queryData = QueryData::buildWithMapper($query, PluginModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns the item for given id
     *
     * @param int $pluginId
     *
     * @return QueryResult<PluginModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getById(int $pluginId): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(PluginModel::getCols())
            ->where('id = :id')
            ->bindValues(['id' => $pluginId])
            ->limit(1);

        $queryData = QueryData::buildWithMapper($query, PluginModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * Returns all the items
     *
     * @return QueryResult<PluginModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAll(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(PluginModel::getCols())
            ->orderBy(['name']);

        return $this->db->runQuery(QueryData::buildWithMapper($query, PluginModel::class));
    }

    /**
     * Returns all the items for given ids
     *
     * @param int[] $pluginsId
     *
     * @return QueryResult<PluginModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getByIdBatch(array $pluginsId): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(PluginModel::getCols())
            ->where('id IN (:ids)', ['ids' => $pluginsId])
            ->orderBy(['id']);

        $queryData = QueryData::buildWithMapper($query, PluginModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * Deletes all the items for given ids
     *
     * @param int[] $pluginsId
     *
     * @return QueryResult<Simple>
     * @throws SPException
     * @throws ConstraintException
     * @throws QueryException
     */
    public function deleteByIdBatch(array $pluginsId): QueryResult
    {
        if (empty($pluginsId)) {
            return new QueryResult([]);
        }

        $query = $this->queryFactory
            ->newDelete()
            ->from(self::TABLE)
            ->where('id IN (:ids)', ['ids' => $pluginsId]);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while deleting the plugins'));

        return $this->db->runQuery($queryData);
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
            ->from(self::TABLE)
            ->where('id = :id', ['id' => $id])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while deleting the plugin'));

        return $this->db->runQuery($queryData);
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     *
     * @return QueryResult<PluginModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(PluginModel::getCols())
            ->orderBy(['name', 'id'])
            ->limit($itemSearchData->getLimitCount())
            ->offset($itemSearchData->getLimitStart());

        if ($itemSearchData->hasSearchString()) {
            $query->where('name LIKE :name');

            $search = $itemSearchData->getSearchPattern();

            $query->bindValues(['name' => $search]);
        }

        $queryData = QueryData::build($query)->setMapClassName(PluginModel::class);

        return $this->db->runQuery($queryData, true);
    }

    /**
     * Returns a plugin's data by its name
     *
     * @param string $name
     *
     * @return QueryResult<PluginModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getByName(string $name): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(self::TABLE)
            ->cols(PluginModel::getCols())
            ->where('name = :name', ['name' => $name])
            ->limit(1);

        $queryData = QueryData::buildWithMapper($query, PluginModel::class);

        return $this->db->runQuery($queryData);
    }

    /**
     * Changes the plugin's status
     *
     * @param int $id
     * @param bool $enabled
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function toggleEnabled(int $id, bool $enabled): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(self::TABLE)
            ->cols(['enabled' => $enabled])
            ->where('id = :id', ['id' => $id])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the plugin'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Changes the plugin's status
     *
     * @param string $name
     * @param bool $enabled
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function toggleEnabledByName(string $name, bool $enabled): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(self::TABLE)
            ->cols(['enabled' => $enabled])
            ->where('name = :name', ['name' => $name])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the plugin'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Changes the plugin's status
     *
     * @param int $id
     * @param bool $available
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function toggleAvailable(int $id, bool $available): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(self::TABLE)
            ->cols(['available' => $available, 'enabled' => 0])
            ->where('id = :id', ['id' => $id])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the plugin'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Changes the plugin's status
     *
     * @param string $name
     * @param bool $available
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function toggleAvailableByName(string $name, bool $available): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(self::TABLE)
            ->cols(['available' => $available, 'enabled' => 0])
            ->where('name = :name', ['name' => $name])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the plugin'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }

    /**
     * Resets a plugin's data
     *
     * @param int $id The plugin id
     *
     * @return int
     * @throws ConstraintException
     * @throws QueryException
     */
    public function resetById(int $id): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(self::TABLE)
            ->cols(['data' => null])
            ->where('id = :id', ['id' => $id])
            ->limit(1);

        $queryData = QueryData::build($query)->setOnErrorMessage(__u('Error while updating the plugin'));

        return $this->db->runQuery($queryData)->getAffectedNumRows();
    }
}
