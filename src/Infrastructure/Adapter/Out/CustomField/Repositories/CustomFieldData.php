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

namespace SP\Infrastructure\Adapter\Out\CustomField\Repositories;

use Exception;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\CustomField\Models\CustomFieldData as CustomFieldDataModel;
use SP\Domain\CustomField\Ports\CustomFieldDataRepository;
use SP\Infrastructure\Adapter\Out\Common\Repositories\BaseRepository;
use SP\Infrastructure\Adapter\Out\Common\Repositories\RepositoryItemTrait;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;

/**
 * Class CustomFieldData
 *
 * @implements CustomFieldDataRepository<CustomFieldDataModel>
 */
final class CustomFieldData extends BaseRepository implements CustomFieldDataRepository
{
    use RepositoryItemTrait;

    /**
     * Updates an item
     *
     * @param CustomFieldDataModel $customFieldData
     *
     * @return int
     * @throws QueryException
     * @throws ConstraintException
     */
    public function update(CustomFieldDataModel $customFieldData): int
    {
        $query = $this->queryFactory
            ->newUpdate()
            ->table(CustomFieldDataModel::TABLE)
            ->cols($customFieldData->toArray(['data', 'key']))
            ->where('moduleId = :moduleId')
            ->where('itemId = :itemId')
            ->where('definitionId = :definitionId')
            ->bindValues(
                [
                    'moduleId' => $customFieldData->getModuleId(),
                    'itemId' => $customFieldData->getItemId(),
                    'definitionId' => $customFieldData->getDefinitionId(),
                ]
            );

        return $this->db->runQuery(QueryData::build($query))->getAffectedNumRows();
    }

    /**
     * Check whether the item has custom fields with data
     *
     * @param int $itemId
     * @param int $moduleId
     * @param int $definitionId
     * @return bool
     * @throws ConstraintException
     * @throws QueryException
     */
    public function checkExists(int $itemId, int $moduleId, int $definitionId): bool
    {
        $query = $this->queryFactory
            ->newSelect()
            ->cols(['itemId'])
            ->from(CustomFieldDataModel::TABLE)
            ->where('moduleId = :moduleId')
            ->where('itemId = :itemId')
            ->where('definitionId = :definitionId')
            ->bindValues(
                [
                    'moduleId' => $moduleId,
                    'itemId' => $itemId,
                    'definitionId' => $definitionId,
                ]
            );

        return $this->db->runQuery(QueryData::build($query))->getNumRows() > 0;
    }

    /**
     * Creates an item
     *
     * @param CustomFieldDataModel $customFieldData
     *
     * @return QueryResult<Simple>
     * @throws QueryException
     * @throws ConstraintException
     */
    public function create(CustomFieldDataModel $customFieldData): QueryResult
    {
        $query = $this->queryFactory
            ->newInsert()
            ->into(CustomFieldDataModel::TABLE)
            ->cols(CustomFieldDataModel::getCols())
            ->bindValues([
                             'itemId' => $customFieldData->getItemId(),
                             'moduleId' => $customFieldData->getModuleId(),
                             'definitionId' => $customFieldData->getDefinitionId(),
                             'data' => $customFieldData->getData(),
                             'key' => $customFieldData->getKey(),
                         ]);

        return $this->db->runQuery(QueryData::build($query));
    }

    /**
     * Delete the module's custom field data
     *
     * @param int[] $itemIds
     * @param int $moduleId
     *
     * @return QueryResult<Simple>
     * @throws QueryException
     * @throws ConstraintException
     */
    public function deleteBatch(array $itemIds, int $moduleId): QueryResult
    {
        if (empty($itemIds)) {
            return new QueryResult([]);
        }

        $query = $this->queryFactory
            ->newDelete()
            ->from(CustomFieldDataModel::TABLE)
            ->where('itemId IN (:itemIds)')
            ->where('moduleId = :moduleId')
            ->bindValues(['itemIds' => $itemIds, 'moduleId' => $moduleId]);

        return $this->db->runQuery(QueryData::build($query));
    }

    /**
     * Delete one field's value, leaving the item's other fields alone.
     *
     * deleteBatch() is keyed on the item and the module only, which is what deleting the item
     * itself wants. Clearing a single field needs the definition in the WHERE too, or it takes
     * every other field on the item with it.
     *
     * @param int $itemId
     * @param int $moduleId
     * @param int $definitionId
     *
     * @return QueryResult<Simple>
     * @throws QueryException
     * @throws ConstraintException
     */
    public function deleteForDefinition(int $itemId, int $moduleId, int $definitionId): QueryResult
    {
        $query = $this->queryFactory
            ->newDelete()
            ->from(CustomFieldDataModel::TABLE)
            ->where('moduleId = :moduleId')
            ->where('itemId = :itemId')
            ->where('definitionId = :definitionId')
            ->bindValues(
                [
                    'moduleId' => $moduleId,
                    'itemId' => $itemId,
                    'definitionId' => $definitionId,
                ]
            );

        return $this->db->runQuery(QueryData::build($query));
    }

    /**
     * Returns all the items
     *
     * @return QueryResult<CustomFieldDataModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAll(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(CustomFieldDataModel::TABLE)
            ->cols(CustomFieldDataModel::getColsWithPreffix(CustomFieldDataModel::TABLE));

        return $this->db->runQuery(QueryData::buildWithMapper($query, CustomFieldDataModel::class));
    }

    /**
     * Returns all the items that were encrypted
     *
     * @return QueryResult<CustomFieldDataModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function getAllEncrypted(): QueryResult
    {
        $query = $this->queryFactory
            ->newSelect()
            ->from(CustomFieldDataModel::TABLE)
            ->cols(CustomFieldDataModel::getColsWithPreffix(CustomFieldDataModel::TABLE))
            ->where('`key` IS NOT NULL')
            ->orderBy(['definitionId ASC']);

        return $this->db->runQuery(QueryData::buildWithMapper($query, CustomFieldDataModel::class));
    }

    /**
     * Returns the module's item for given id
     *
     * @param int $moduleId
     * @param int|null $itemId
     *
     * @return QueryResult<Simple>
     * @throws Exception
     */
    public function getForModuleAndItemId(int $moduleId, ?int $itemId): QueryResult
    {
        // Aliased explicitly: CF_Definition.id/name and CF_Type.id/name would otherwise
        // collide as bare "id"/"name" columns, and the consumer (ItemTrait::getCustomFieldsForItem())
        // reads these exact keys off each result row.
        $cols = [
            'CF_Definition.id AS definitionId',
            'CF_Definition.name AS definitionName',
            'CF_Definition.moduleId',
            'CF_Definition.required',
            'CF_Definition.help',
            'CF_Definition.showInList',
            'CF_Definition.isEncrypted',
            'CF_Data.data',
            'CF_Data.key',
            'CF_Type.id AS typeId',
            'CF_Type.name AS typeName',
            'CF_Type.text AS typeText',
        ];

        $query = $this->queryFactory
            ->newSelect()
            ->from('CustomFieldDefinition AS CF_Definition')
            ->cols($cols)
            ->leftJoin(
                'CustomFieldData AS CF_Data',
                'CF_Data.definitionId = CF_Definition.id AND CF_Data.itemId = :itemId'
            )
            ->innerJoin('CustomFieldType as CF_Type', 'CF_Type.id = CF_Definition.typeId')
            ->where('CF_Definition.moduleId = :moduleId')
            ->orderBy(['CF_Definition.required DESC', 'CF_Definition.name ASC'])
            ->bindValues([
                             'moduleId' => $moduleId,
                             'itemId' => $itemId
                         ]);

        return $this->db->runQuery(QueryData::build($query));
    }
}
