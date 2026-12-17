<?php
/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2023, Rubén Domínguez nuxsmin@$syspass.org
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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\User;

use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;

use Exception;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Common\Adapters\ItemTrait;
use function SP\__u;
use function SP\processException;

/**
 * Class SaveCreateController
 */
final class SaveCreateController extends UserSaveBase
{
    use ItemTrait;


    /**
     * @return ActionResponse
     */
    #[Action(ResponseType::JSON)]
    public function saveCreateAction(): ActionResponse
    {
        try {
            if (!$this->acl->checkUserAccess(AclActionsInterface::USER_CREATE)) {
                return ActionResponse::error(__u('You don\'t have permission to do this operation'));
            }

            $this->form->validateFor(AclActionsInterface::USER_CREATE);

            $itemData = $this->form->getItemData();

            $this->assertProfileIsAssignable($itemData);

            $id = $this->userService->create($itemData);

            $this->eventDispatcher->notify(new Event(
                'create.user',
                $this,
                EventMessage::build()
                        ->addDescription(__u('User added'))
                        ->addDetail(__u('User'), $itemData->getName())
            ));

            $this->addCustomFieldsForItem(AclActionsInterface::USER, $id, $this->request, $this->customFieldService);

            $mailError = $this->checkChangeUserPass($id, $itemData);

            return ActionResponse::ok(__u('User added'), $mailError);
        } catch (ValidationException $e) {
            return ActionResponse::error($e->getMessage());
        } catch (Exception $e) {
            processException($e);

            $this->eventDispatcher->notify(new Event('exception', $e));

            return ActionResponse::error($e->getMessage());
        }
    }
}
