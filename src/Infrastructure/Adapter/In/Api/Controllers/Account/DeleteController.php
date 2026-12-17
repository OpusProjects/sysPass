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
use SP\Domain\Api\Dtos\ApiResponse;
use SP\Domain\Account\Dtos\AccountEnrichedDto;
use SP\Domain\Core\Acl\AclActionsInterface;

use function SP\__;
use function SP\__u;

/**
 * Class DeleteController
 */
final class DeleteController extends AccountBase
{
    /**
     * deleteAction
     */
    public function deleteAction(): ApiResponse
    {
        $this->setupApi(AclActionsInterface::ACCOUNT_DELETE);

        $id = $this->apiService->getParamInt('id', true);

        $accountDetails = $this->accountService->getByIdEnriched($id);

        $this->checkAccountAccess(
            AclActionsInterface::ACCOUNT_DELETE,
            $this->accountService->withUserGroups(
                $this->accountService->withUsers(new AccountEnrichedDto($accountDetails))
            )
        );

        $this->accountService->delete($id);
        // Nothing in the database ties them to the item, so they stay when it goes.
        $this->customFieldService->delete([(int)$id], AclActionsInterface::ACCOUNT);

        $this->eventDispatcher->notify(new Event(
            'delete.account',
            $this,
            EventMessage::build()
                    ->addDescription(__u('Account removed'))
                    ->addDetail(__u('Name'), $accountDetails->getName())
                    ->addDetail(__u('Client'), $accountDetails->getClientName())
                    ->addDetail('ID', $id)
        ));

        return ApiResponse::makeSuccess($accountDetails, __('Account removed'), $id);
    }
}
