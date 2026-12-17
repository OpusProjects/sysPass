<?php
/*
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

namespace SP\Infrastructure\Adapter\In\Api\Controllers\UserGroup;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Api\Dtos\ApiResponse;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\User\Models\UserGroup;

use function SP\__;
use function SP\__u;

/**
 * Class EditController
 */
final class EditController extends UserGroupBase
{
    /**
     * editAction
     */
    public function editAction(): ApiResponse
    {
        $this->setupApi(AclActionsInterface::GROUP_EDIT);

        $userGroupData = $this->buildUserGroupData();

        $this->userGroupService->update($userGroupData);

        $this->eventDispatcher->notify(new Event(
            'edit.userGroup',
            $this,
            EventMessage::build()
                    ->addDescription(__u('Group updated'))
                    ->addDetail(__u('Name'), $userGroupData->getName())
                    ->addDetail('ID', $userGroupData->getId())
                    ->addExtra('userGroupId', $userGroupData->getId())
        ));

        return ApiResponse::makeSuccess($userGroupData, __('Group updated'), $userGroupData->getId());
    }

    /**
     * @return UserGroup
     * @throws ServiceException
     */
    private function buildUserGroupData(): UserGroup
    {
        // What the caller does not send keeps its stored value, as editing a user does. It used to
        // be written as empty, so changing a name erased the rest. Sent empty, it is cleared.
        $stored = $this->userGroupService->getById((int)$this->apiService->getParamInt('id', true));

        return new UserGroup([
            'id' => $stored->getId(),
            'name' => $this->apiService->getParamString('name', true),
            'description' => $this->apiService->getParamString('description') ?? $stored->getDescription(),
            // Null leaves the members alone.
            // An id that is not a number is one that does not exist, and is refused as such.
            'users' => ($users = $this->apiService->getParamArray('usersId')) === null
                ? null
                : array_map(static fn($id) => (int)filter_var($id, FILTER_VALIDATE_INT), $users),
        ]);
    }
}
