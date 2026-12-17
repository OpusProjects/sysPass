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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\AccountManager;

use SP\Application\Application;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Account\Dtos\AccountUpdateBulkDto;
use SP\Application\Account\Ports\AccountHistoryService;
use SP\Application\Account\Ports\AccountPresetService;
use SP\Application\Account\Ports\AccountService;
use SP\Domain\Auth\Services\AuthException;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Infrastructure\Adapter\In\Web\Controllers\ControllerBase;
use SP\Infrastructure\Adapter\In\Web\Forms\AccountForm;
use SP\Domain\Common\Adapters\ItemTrait;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\WebControllerHelper;
use SP\Infrastructure\Util\Util;

use function SP\__u;

/**
 * Class AccountManagerController
 *
 * @package SP\Infrastructure\Adapter\In\Web\Controllers
 */
final class SaveBulkEditController extends ControllerBase
{
    use ItemTrait;

    private readonly AccountForm $accountForm;

    /**
     * @throws AuthException
     * @throws SessionTimeout
     */
    public function __construct(
        Application                            $application,
        WebControllerHelper                    $webControllerHelper,
        private readonly AccountService        $accountService,
        private readonly AccountHistoryService $accountHistoryService,
        AccountPresetService                   $accountPresetService
    ) {
        parent::__construct($application, $webControllerHelper);

        $this->accountForm = new AccountForm($application, $this->request, $accountPresetService);

        $this->checkLoggedIn();
    }

    /**
     * saveBulkEditAction
     *
     * @return ActionResponse
     * @throws SPException
     */
    #[Action(ResponseType::JSON)]
    public function saveBulkEditAction(): ActionResponse
    {
        if (!$this->acl->checkUserAccess(AclActionsInterface::ACCOUNTMGR)) {
            return ActionResponse::error(__u('You don\'t have permission to do this operation'));
        }

        $rawItemsId = $this->request->analyzeString('itemsId');

        // itemsIdAdapter() takes a non-nullable string, and an empty one would explode() into
        // a single "" — i.e. account id 0 — so an absent field has to be rejected here rather
        // than fataling or silently targeting a bogus id.
        if (empty($rawItemsId)) {
            return ActionResponse::error(__u('No items selected'));
        }

        $itemsId = Util::itemsIdAdapter($rawItemsId);

        $accountBulkDto = new AccountUpdateBulkDto(
            $itemsId,
            array_map(
                fn(int $id) => $this->accountForm
                    ->validateFor(AclActionsInterface::ACCOUNTMGR_BULK_EDIT, $id)
                    ->getItemData(),
                $itemsId
            )
        );

        $this->accountService->updateBulk($accountBulkDto);

        // Only once the edit is saved: a refused edit must not cost the accounts their history.
        if ($this->request->analyzeBool('delete_history', false)) {
            $this->accountHistoryService->deleteByAccountIdBatch($itemsId);
        }

        $this->eventDispatcher->notify(new Event('edit.account.bulk', $this, EventMessage::build(__u('Accounts updated'))));

        return ActionResponse::ok(__u('Accounts updated'));
    }
}
