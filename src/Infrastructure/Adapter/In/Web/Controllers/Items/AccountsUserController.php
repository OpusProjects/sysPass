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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\Items;

use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Application\Application;
use SP\Application\Account\Ports\AccountService;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Infrastructure\Adapter\In\Web\Controllers\SimpleControllerBase;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\SimpleControllerHelper;
use stdClass;

use function SP\__;

/**
 * Class AccountsUserController
 */
final class AccountsUserController extends SimpleControllerBase
{
    private AccountService $accountService;

    public function __construct(
        Application $application,
        SimpleControllerHelper $simpleControllerHelper,
        AccountService $accountService
    ) {
        parent::__construct($application, $simpleControllerHelper);

        $this->checks();

        $this->accountService = $accountService;
    }

    /**
     * Return the accounts visible to the user
     *
     * @param  int|null  $accountId
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    #[Action(ResponseType::JSON)]
    public function accountsUserAction(?int $accountId = null): ActionResponse
    {
        $outItems = [];

        $parentId = $this->getParentId($accountId);

        foreach ($this->accountService->getForUser($accountId) as $account) {
            $obj = new stdClass();
            $obj->id = $account['id'];
            $obj->name = $account['clientName'].' - '.$account['name'];

            $outItems[] = $obj;

            if ((int)$obj->id === $parentId) {
                $parentId = null;
            }
        }

        // The account it is linked to may not be one of those the user can see. Without an option
        // for it the form was sent with none selected, and saving any change undid the link. Only
        // its identifier is given, as its name is not for this user to read.
        if ($parentId !== null) {
            $obj = new stdClass();
            $obj->id = $parentId;
            $obj->name = sprintf('%s #%d', __('Linked Account'), $parentId);

            $outItems[] = $obj;
        }

        return ActionResponse::ok('', $outItems);
    }

    /**
     * The account that an account the user can see is linked to, if it still exists
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    private function getParentId(?int $accountId): ?int
    {
        if (!$accountId) {
            return null;
        }

        try {
            $parentId = (int)$this->accountService->getByIdEnrichedForUser($accountId)->getParentId();

            return $parentId > 0 ? $this->accountService->getById($parentId)->getId() : null;
        } catch (NoSuchItemException) {
            return null;
        }
    }
}
