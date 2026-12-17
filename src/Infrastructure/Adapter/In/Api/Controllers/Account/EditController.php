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

namespace SP\Infrastructure\Adapter\In\Api\Controllers\Account;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Account\Dtos\AccountUpdateDto;
use SP\Domain\Api\Dtos\ApiResponse;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Account\Dtos\AccountEnrichedDto;
use SP\Domain\Core\Acl\AclActionsInterface;

use function SP\__;
use function SP\__u;

/**
 * Class EditController
 */
final class EditController extends AccountBase
{
    /**
     * editAction
     */
    public function editAction(): ApiResponse
    {
        $this->setupApi(AclActionsInterface::ACCOUNT_EDIT);

        $accountUpdateDto = $this->buildAccountUpdateDto();

        // Authorise against the stored account before any of it is overwritten.
        $this->checkAccountAccess(
            AclActionsInterface::ACCOUNT_EDIT,
            $this->accountService->withUserGroups(
                $this->accountService->withUsers(
                    new AccountEnrichedDto($this->accountService->getByIdEnriched($accountUpdateDto->id))
                )
            )
        );

        // The expiry only, not the whole preset check: an edit carries no password, and
        // validating one against the policy would refuse every edit while a fixed preset existed.
        // The lifetime a fixed preset sets is a maximum, and `expireDate` is a parameter here.
        $accountUpdateDto = $this->accountPresetService->checkPasswordExpiry($accountUpdateDto);

        $this->accountService->update($accountUpdateDto->id, $accountUpdateDto);

        $accountDetails = $this->accountService->getByIdEnriched($accountUpdateDto->id);

        $this->eventDispatcher->notify(new Event(
            'edit.account',
            $this,
            EventMessage::build()
                    ->addDescription(__u('Account updated'))
                    ->addDetail(__u('Name'), $accountDetails->getName())
                    ->addDetail(__u('Client'), $accountDetails->getClientName())
                    ->addDetail('ID', $accountDetails->getId())
        ));

        return ApiResponse::makeSuccess($accountDetails, __('Account updated'), $accountUpdateDto->id);
    }

    /**
     * @throws ServiceException
     */
    private function buildAccountUpdateDto(): AccountUpdateDto
    {
        $id = (int)$this->apiService->getParamInt('id', true);

        // What the caller does not send keeps its stored value, as editing a user does. It used to
        // be written as empty, so an edit of the name erased the login, the address and the notes
        // and took the account from its parent. Sent empty, it is cleared.
        $stored = $this->accountService->getByIdEnriched($id);

        return new AccountUpdateDto(
            id: $id,
            clientId: $this->apiService->getParamInt('clientId', true),
            categoryId: $this->apiService->getParamInt('categoryId', true),
            userId: $this->apiService->getParamInt('userId', false),
            userGroupId: $this->apiService->getParamInt('userGroupId', false),
            userEditId: $this->context->getUserData()->id,
            parentId: $this->getParentId(
                $this->apiService->getParamInt('parentId'),
                $stored->getParentId(),
                $stored->getId()
            ),
            passDateChange: $this->apiService->getParamInt('expireDate'),
            name: $this->apiService->getParamString('name', true),
            login: $this->apiService->getParamString('login') ?? $stored->getLogin(),
            url: $this->apiService->getParamString('url') ?? $stored->getUrl(),
            notes: $this->apiService->getParamString('notes') ?? $stored->getNotes(),
            isPrivate: (bool)($this->apiService->getParamInt('private') ?? $stored->getIsPrivate()),
            isPrivateGroup: (bool)($this->apiService->getParamInt('privateGroup') ?? $stored->getIsPrivateGroup()),
            // null rather than [], so that an edit which says nothing about tags leaves them
            // alone. An empty array now means "clear them", which is what it reads as.
            tags: ($tags = $this->apiService->getParamArray('tagsId', false)) === null
                ? null
                : array_map(intval(...), $tags),
        );
    }
}
