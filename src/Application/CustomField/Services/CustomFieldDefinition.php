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

namespace SP\Application\CustomField\Services;

use SP\Domain\CustomField\Models\CustomFieldDefinitionList as CustomFieldDefinitionListModel;
use SP\Domain\Http\Code;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Application\Application;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\CustomField\Models\CustomFieldDefinition as CustomFieldDefinitionModel;
use SP\Domain\CustomField\Ports\CustomFieldDefinitionRepository;
use SP\Application\CustomField\Ports\CustomFieldDefinitionService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class CustomFieldDefinition
 *
 * @template T of CustomFieldDefinitionModel
 */
final class CustomFieldDefinition extends Service implements CustomFieldDefinitionService
{

    /**
     * @param CustomFieldDefinitionRepository<CustomFieldDefinitionModel> $customFieldDefinitionRepository
     */
    public function __construct(
        Application                                      $application,
        private readonly CustomFieldDefinitionRepository $customFieldDefinitionRepository
    ) {
        parent::__construct($application);
    }

    /**
     * @return QueryResult<CustomFieldDefinitionListModel>
     * @throws ConstraintException
     * @throws QueryException
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        return $this->customFieldDefinitionRepository->search($itemSearchData);
    }

    /**
     * Deletes all the items for given ids
     *
     * @param int[] $ids
     *
     * @throws ServiceException
     */
    public function deleteByIdBatch(array $ids): void
    {
        $this->customFieldDefinitionRepository->transactionAware(
            function () use ($ids) {
                $affectedNumRows = $this->customFieldDefinitionRepository->deleteByIdBatch($ids)->getAffectedNumRows();

                // Fewer rows than ids means at least one was already gone, and reporting that as
                // a full removal is the defect the other nine services refuse. Inside the
                // transaction, so the refusal takes the partial delete with it.
                if ($affectedNumRows !== count($ids)) {
                    throw ServiceException::warning(__u('Error while deleting the fields'));
                }
            },
            $this
        );
    }

    /**
     * @param CustomFieldDefinitionModel $customFieldDefinition
     * @throws ConstraintException
     * @throws QueryException
     */
    public function update(CustomFieldDefinitionModel $customFieldDefinition): void
    {
        self::assertKnownModule($customFieldDefinition);

        // An update whose WHERE matched nothing has not updated anything, and answering the caller
        // with success for it reports an edit of something since deleted as saved. The repository
        // already counts the rows, and the connection sets FOUND_ROWS, so a save that changes no
        // field still matches its row and is not mistaken for a missing one. This is the check
        // eight of the other services already make.
        if ($this->customFieldDefinitionRepository->update($customFieldDefinition) === 0) {
            throw NoSuchItemException::info(__u('Field not found'));
        }
    }

    /**
     * @param int $id
     * @return CustomFieldDefinitionModel
     * @throws NoSuchItemException
     */
    public function getById(int $id): CustomFieldDefinitionModel
    {
        $result = $this->customFieldDefinitionRepository->getById($id);

        if ($result->getNumRows() === 0) {
            throw NoSuchItemException::info(__u('Field not found'));
        }

        return $result->getData(CustomFieldDefinitionModel::class);
    }

    /**
     * @throws ServiceException
     */
    public function changeModule(CustomFieldDefinitionModel $customFieldDefinition): int
    {
        return $this->customFieldDefinitionRepository->transactionAware(
            function () use ($customFieldDefinition) {
                $this->customFieldDefinitionRepository->delete($customFieldDefinition->getId() ?? 0);

                return $this->customFieldDefinitionRepository->create($customFieldDefinition)->getLastId();
            },
            $this
        );
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function delete(int $id): void
    {
        if ($this->customFieldDefinitionRepository->delete($id)->getAffectedNumRows() === 0) {
            throw NoSuchItemException::info(__u('Field not found'));
        }
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function create(CustomFieldDefinitionModel $customFieldDefinition): int
    {
        self::assertKnownModule($customFieldDefinition);

        return $this->customFieldDefinitionRepository->create($customFieldDefinition)->getLastId();
    }

    /**
     * Get all items
     *
     * @return T[]
     */
    public function getAll(): array
    {
        return $this->customFieldDefinitionRepository->getAll()->getDataAsArray(CustomFieldDefinitionModel::class);
    }

    /**
     * Refuses a definition for a module custom fields do not belong to
     *
     * The web form asked for a module and the API did not: `moduleId` is required there, but 0
     * passed the check, and the column has no foreign key, so a definition attached to nothing was
     * stored and appeared on no screen. Here, where both arrive.
     *
     * @throws ValidationException
     */
    private static function assertKnownModule(CustomFieldDefinitionModel $customFieldDefinition): void
    {
        if (!in_array((int)$customFieldDefinition->getModuleId(), CustomFieldDefinitionModel::MODULES, true)) {
            throw ValidationException::error(__u('Field module not set'), null, Code::BAD_REQUEST->value);
        }
    }
}
