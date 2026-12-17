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

use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\User\Models\User;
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
 * Class SaveEditController
 */
final class SaveEditController extends UserSaveBase
{
    use ItemTrait;


    /**
     * Saves edit action
     *
     * @param  int  $id
     *
     * @return ActionResponse
     */
    #[Action(ResponseType::JSON)]
    public function saveEditAction(int $id): ActionResponse
    {
        try {
            if (!$this->acl->checkUserAccess(AclActionsInterface::USER_EDIT)) {
                return ActionResponse::error(__u('You don\'t have permission to do this operation'));
            }

            $this->form->validateFor(AclActionsInterface::USER_EDIT, $id);

            $itemData = $this->keepHiddenFlags($id, $this->form->getItemData());

            $this->assertProfileIsAssignable($itemData);

            $this->resetTotpIfAsked($id, $itemData);

            $this->userService->update($itemData);

            $this->eventDispatcher->notify(new Event(
                'edit.user',
                $this,
                EventMessage::build()
                        ->addDescription(__u('User updated'))
                        ->addDetail(__u('User'), $itemData->getName())
                        ->addExtra('userId', $id)
            ));

            $this->updateCustomFieldsForItem(AclActionsInterface::USER, $id, $this->request, $this->customFieldService);

            $mailError = null;

            // Without mail the flag is the one that was there before, and nothing can be sent.
            if ($this->configData->isMailEnabled()) {
                $mailError = $this->checkChangeUserPass($id, $itemData);
            }

            return ActionResponse::ok(__u('User updated'), $mailError);
        } catch (ValidationException $e) {
            return ActionResponse::error($e->getMessage());
        } catch (Exception $e) {
            processException($e);

            $this->eventDispatcher->notify(new Event('exception', $e));

            return ActionResponse::error($e->getMessage());
        }
    }

    /**
     * Keep the flags that the form did not offer, which arrive as if they had been turned off
     *
     * Only an application administrator is shown the administrator ones, and the password change is
     * shown only where there is mail to ask for it.
     *
     * @throws SPException
     */
    private function keepHiddenFlags(int $id, User $itemData): User
    {
        $isAdminApp = (bool)$this->userDto->isAdminApp;
        $isMailEnabled = $this->configData->isMailEnabled();

        if ($isAdminApp && $isMailEnabled) {
            return $itemData;
        }

        $stored = $this->userService->getById($id);
        $hidden = [];

        if (!$isAdminApp) {
            // The application administrator flag is not one of them: whoever has it can only be
            // edited by another one.
            $hidden['isAdminAcc'] = $stored->isAdminAcc();
        }

        if (!$isMailEnabled) {
            $hidden['isChangePass'] = $stored->isChangePass();
        }

        return $itemData->mutate($hidden);
    }
}
