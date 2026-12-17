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

use SP\Domain\Core\Acl\AclInterface;
use SP\Application\Client\Ports\ClientService;
use SP\Domain\Client\Ports\ClientAdapter;
use SP\Application\Api\Ports\ApiService;
use SP\Application\Application;
use SP\Infrastructure\Bootstrap\Router;
use SP\Domain\CustomField\Models\CustomFieldData;
use SP\Application\CustomField\Ports\CustomFieldDataService;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Api\Dtos\ApiResponse;
use SP\Domain\Core\Acl\AclActionsInterface;

use function SP\__;
use function SP\__u;

/**
 * Class DeleteController
 */
final class DeleteController extends ClientBase
{
    /**
     * @param CustomFieldDataService<CustomFieldData> $customFieldService
     */
    public function __construct(
        Application            $application,
        Router                  $router,
        ApiService    $apiService,
        AclInterface  $acl,
        ClientService $clientService,
        ClientAdapter $clientAdapter,
        private readonly CustomFieldDataService $customFieldService
    ) {
        parent::__construct($application, $router, $apiService, $acl, $clientService, $clientAdapter);
    }

    /**
     * deleteAction
     */
    public function deleteAction(): ApiResponse
    {
        $this->setupApi(AclActionsInterface::CLIENT_DELETE);

        $id = $this->apiService->getParamInt('id', true);

        $clientData = $this->clientService->getById($id);

        $this->clientService->delete($id);
        // Nothing in the database ties them to the item, so they stay when it goes.
        $this->customFieldService->delete([(int)$id], AclActionsInterface::CLIENT);

        $this->eventDispatcher->notify(new Event(
            'delete.client',
            $this,
            EventMessage::build()
                    ->addDescription(__u('Client deleted'))
                    ->addDetail(__u('Name'), $clientData->getName())
                    ->addDetail('ID', $id)
        ));

        return ApiResponse::makeSuccess($clientData, __('Client deleted'), $id);
    }
}
