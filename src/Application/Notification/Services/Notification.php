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

namespace SP\Application\Notification\Services;

use SP\Application\Application;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Notification\Models\Notification as NotificationModel;
use SP\Domain\Notification\Ports\NotificationRepository;
use SP\Application\Notification\Ports\NotificationService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class NotificationService
 *
 * @implements NotificationService<NotificationModel>
 */
final class Notification extends Service implements NotificationService
{

    /**
     * @param NotificationRepository<NotificationModel> $notificationRepository
     */
    public function __construct(
        Application                             $application,
        private readonly NotificationRepository $notificationRepository
    ) {
        parent::__construct($application);
    }

    /**
     * Creates an item
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function create(NotificationModel $notification): int
    {
        return $this->notificationRepository->create($notification)->getLastId();
    }

    /**
     * Updates an item
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     */
    public function update(NotificationModel $notification): int
    {
        // The update is by id alone, so without this an id is all it takes to rewrite somebody
        // else's notification — or to reassign it. getById() applies the same rule the rest of
        // this service does: an administrator may touch any notification, anybody else only
        // their own, and an id that is not theirs is reported as not found.
        $this->checkUserAccess($this->getById($notification->getId() ?? 0));

        return $this->notificationRepository->update($notification);
    }

    /**
     * Returns the items with the given ids
     *
     * @param int[] $ids
     *
     * @return array<NotificationModel>
     */
    public function getByIdBatch(array $ids): array
    {
        return $this->notificationRepository
            ->getByIdBatch($ids)
            ->getDataAsArray(NotificationModel::class);
    }

    /**
     * Deletes an item preserving the sticky ones
     *
     * @return NotificationService<NotificationModel>
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     */
    public function delete(int $id): NotificationService
    {
        // Whose notification it is, before removing it. `getById()` applies the same check
        // `setCheckedById()` makes, and reading it first is what the REST delete already did in
        // order to build its event message — so that door was guarded by accident while the web's
        // called straight through to the repository, where the only condition is `sticky = 0`.
        // `NOTIFICATION_DELETE` is not an administrator's permission, so that left any signed-in
        // user able to delete any other user's notification by its id.
        $this->checkUserAccess($this->getById($id));

        if ($this->notificationRepository->delete($id)->getAffectedNumRows() === 0) {
            throw NoSuchItemException::info(__u('Notification not found'));
        }

        return $this;
    }

    /**
     * Deletes an item
     *
     * @return NotificationService<NotificationModel>
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     */
    public function deleteAdmin(int $id): NotificationService
    {
        if ($this->notificationRepository->deleteAdmin($id)->getAffectedNumRows() === 0) {
            throw NoSuchItemException::info(__u('Notification not found'));
        }

        return $this;
    }

    /**
     * Deletes an item
     *
     * @param int[] $ids
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    public function deleteAdminBatch(array $ids): int
    {
        $count = $this->notificationRepository->deleteAdminBatch($ids)->getAffectedNumRows();

        if ($count !== count($ids)) {
            throw ServiceException::warning(__u('Error while deleting the notifications'));
        }

        return $count;
    }

    /**
     * Deletes all the items for given ids
     *
     * @param int[] $ids
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    public function deleteByIdBatch(array $ids): int
    {
        // Every one of them, before any of them: a selection is the same door as a single delete,
        // and checking after the fact would mean having already removed somebody else's.
        foreach ($ids as $id) {
            $this->checkUserAccess($this->getById((int)$id));
        }

        $count = $this->notificationRepository->deleteByIdBatch($ids)->getAffectedNumRows();

        if ($count !== count($ids)) {
            throw ServiceException::warning(__u('Error while deleting the notifications'));
        }

        return $count;
    }

    /**
     * Returns the item for given id
     *
     * @param int $id
     * @return NotificationModel
     * @throws NoSuchItemException
     */
    public function getById(int $id): NotificationModel
    {
        $result = $this->notificationRepository->getById($id);

        if ($result->getNumRows() === 0) {
            throw NoSuchItemException::info(__u('Notification not found'));
        }

        $notification = $result->getData(NotificationModel::class);

        // Anybody can read what is addressed to everybody: it is in their list.
        if ($notification->getUserId() !== null || $notification->isOnlyAdmin()) {
            $this->checkUserAccess($notification);
        }

        return $notification;
    }

    /**
     * Returns all the items
     *
     * @return array<NotificationModel>
     */
    public function getAll(): array
    {
        return $this->notificationRepository
            ->getAll()
            ->getDataAsArray(NotificationModel::class);
    }

    /**
     * Marks a notification as read
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     */
    public function setCheckedById(int $id): void
    {
        $this->checkUserAccess($this->getById($id));

        if ($this->notificationRepository->setCheckedById($id) === 0) {
            throw NoSuchItemException::info(__u('Notification not found'));
        }
    }

    /**
     * Verifies that the current user may access the given notification.
     *
     * Admins may access any notification; regular users only their own.
     * A non-owned id is reported as "not found" to avoid id enumeration.
     *
     * @throws NoSuchItemException
     */
    private function checkUserAccess(NotificationModel $notification): void
    {
        $userData = $this->context->getUserData();

        if (!$userData->isAdminApp && $notification->getUserId() !== ($userData->id ?? 0)) {
            throw NoSuchItemException::info(__u('Notification not found'));
        }
    }

    /**
     * Returns the notifications for a user matching a given date and component
     *
     * @param string $component
     * @param int $id
     * @return array<NotificationModel>
     */
    public function getForUserIdByDate(string $component, int $id): array
    {
        return $this->notificationRepository
            ->getForUserIdByDate($component, $id)
            ->getDataAsArray(NotificationModel::class);
    }

    /**
     * @param int $id
     * @return array<NotificationModel>
     */
    public function getAllForUserId(int $id): array
    {
        return $this->notificationRepository
            ->getAllForUserId($id)
            ->getDataAsArray(NotificationModel::class);
    }

    /**
     * @return array<NotificationModel>
     */
    public function getAllActiveForCurrentUser(): array
    {
        $userData = $this->context->getUserData();
        $userId = $userData->id ?? 0;

        if ($userData->isAdminApp) {
            return $this->notificationRepository
                ->getAllActiveForAdmin($userId)
                ->getDataAsArray(NotificationModel::class);
        }

        return $this->notificationRepository
            ->getAllActiveForUserId($userId)
            ->getDataAsArray(NotificationModel::class);
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     * @return QueryResult<NotificationModel>
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        $userData = $this->context->getUserData();
        $userId = $userData->id ?? 0;

        if ($userData->isAdminApp) {
            return $this->notificationRepository
                ->searchForAdmin($itemSearchData, $userId);
        }

        return $this->notificationRepository
            ->searchForUserId($itemSearchData, $userId);
    }

    /**
     * Searches for items by a given filter
     *
     * @param ItemSearchDto $itemSearchData
     * @param int $userId
     * @return QueryResult<NotificationModel>
     */
    public function searchForUserId(ItemSearchDto $itemSearchData, int $userId): QueryResult
    {
        return $this->notificationRepository->searchForUserId($itemSearchData, $userId);
    }
}
