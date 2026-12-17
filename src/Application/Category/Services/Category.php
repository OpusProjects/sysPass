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

namespace SP\Application\Category\Services;

use Exception;
use SP\Application\Application;
use SP\Domain\Category\Models\Category as CategoryModel;
use SP\Domain\Category\Ports\CategoryRepository;
use SP\Application\Category\Ports\CategoryService;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class Category
 *
 * @implements CategoryService<CategoryModel>
 */
final class Category extends Service implements CategoryService
{
    /**
     * @param CategoryRepository<CategoryModel> $categoryRepository
     */
    public function __construct(
        Application                                  $application,
        private readonly CategoryRepository $categoryRepository
    ) {
        parent::__construct($application);
    }

    /**
     * @param ItemSearchDto $itemSearchData
     * @return QueryResult<CategoryModel>
     * @throws Exception
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        return $this->categoryRepository->search($itemSearchData);
    }

    /**
     * @throws NoSuchItemException
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function getById(int $id): CategoryModel
    {
        $result = $this->categoryRepository->getById($id);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('Category not found'), SPException::INFO);
        }

        return $result->getData(CategoryModel::class);
    }

    /**
     * Returns the item for given id
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function getByName(string $name): ?CategoryModel
    {
        $result = $this->categoryRepository->getByName($name);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('Category not found'), SPException::INFO);
        }

        return $result->getData(CategoryModel::class);
    }

    /**
     * @return CategoryService<CategoryModel>
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     */
    public function delete(int $id): CategoryService
    {
        if ($this->categoryRepository->delete($id)->getAffectedNumRows() === 0) {
            throw new NoSuchItemException(__u('Category not found'), SPException::INFO);
        }

        return $this;
    }

    /**
     * Deletes all the items for given ids
     *
     * @param int[] $ids
     *
     * @throws ServiceException
     * @throws ConstraintException
     * @throws QueryException
     */
    public function deleteByIdBatch(array $ids): void
    {
        // A batch that removed fewer rows than it was given ids has not done what it was asked,
        // and answering the caller with success reports the removal of something another session
        // had already deleted — or of an id that never existed — as done. `=== 0` only refuses
        // when *nothing* matched, so five ids of which one was stale came back as five removed.
        // This is the comparison the other nine services make.
        if ($this->categoryRepository->deleteByIdBatch($ids)->getAffectedNumRows() !== count($ids)) {
            throw new ServiceException(__u('Error while deleting categories'), SPException::WARNING);
        }
    }

    /**
     * @throws SPException
     * @throws DuplicatedItemException
     */
    public function create(CategoryModel $category): int
    {
        return $this->categoryRepository->create($category)->getLastId();
    }

    /**
     * @throws SPException
     * @throws ConstraintException
     * @throws QueryException
     */
    public function update(CategoryModel $category): void
    {
        // An update whose WHERE matched nothing has not updated anything, and answering the
        // caller with success for it means an edit of something that has since been deleted is
        // reported as saved. The repository already counts the rows; this is the check
        // UserProfile's own update() has always made.
        if ($this->categoryRepository->update($category) === 0) {
            throw ServiceException::error(__u('Error while updating the category'));
        }
    }

    /**
     * Get all items from the service's repository
     *
     * @return array<CategoryModel>
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function getAll(): array
    {
        return $this->categoryRepository->getAll()->getDataAsArray(CategoryModel::class);
    }
}
