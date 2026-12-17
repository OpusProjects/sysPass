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

namespace SP\Infrastructure\Adapter\In\Api\Controllers\Client;

use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Api\Dtos\ApiResponse;
use SP\Domain\Client\Models\Client;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Acl\AclActionsInterface;

use function SP\__;
use function SP\__u;

/**
 * Class EditController
 */
final class EditController extends ClientBase
{
    /**
     * editAction
     */
    public function editAction(): ApiResponse
    {
        $this->setupApi(AclActionsInterface::CLIENT_EDIT);

        $clientData = $this->buildClientData();

        $this->clientService->update($clientData);

        $this->eventDispatcher->notify(new Event(
            'edit.client',
            $this,
            EventMessage::build()
                    ->addDescription(__u('Client updated'))
                    ->addDetail(__u('Name'), $clientData->getName())
                    ->addDetail('ID', $clientData->getId())
        ));

        return ApiResponse::makeSuccess($clientData, __('Client updated'), $clientData->getId());
    }

    /**
     * @return Client
     * @throws ServiceException
     */
    private function buildClientData(): Client
    {
        // What the caller does not send keeps its stored value, as editing a user does. It used to
        // be written as empty, so changing a name erased the rest. Sent empty, it is cleared.
        $stored = $this->clientService->getById((int)$this->apiService->getParamInt('id', true));

        return $stored->mutate([
            'name' => $this->apiService->getParamString('name', true),
            'description' => $this->apiService->getParamString('description') ?? $stored->getDescription(),
            'isGlobal' => $this->apiService->getParamInt('global') ?? $stored->getIsGlobal(),
        ]);
    }
}
