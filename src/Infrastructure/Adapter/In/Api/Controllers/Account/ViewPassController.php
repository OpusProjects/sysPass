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

use SP\Domain\Common\Providers\Surrogates;
use SP\Application\Application;
use SP\Infrastructure\Bootstrap\Router;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Account\Ports\AccountAdapter;
use SP\Application\Account\Ports\AccountAclService;
use SP\Application\Account\Ports\AccountPresetService;
use SP\Application\Account\Ports\AccountService;
use SP\Application\Api\Ports\ApiService;
use SP\Application\CustomField\Ports\CustomFieldDataService;
use SP\Domain\Api\Dtos\ApiResponse;
use SP\Domain\Account\Dtos\AccountEnrichedDto;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\InvalidClassException;
use SP\Domain\CustomField\Models\CustomFieldData as CustomFieldDataModel;

use function SP\__u;

/**
 * Class ViewController
 */
final class ViewPassController extends AccountBase
{
    private CryptInterface $crypt;

    /**
     * @param CustomFieldDataService<CustomFieldDataModel> $customFieldService
     * @throws InvalidClassException
     */
    public function __construct(
        Application            $application,
        Router                 $router,
        ApiService             $apiService,
        AclInterface           $acl,
        AccountPresetService   $accountPresetService,
        AccountService         $accountService,
        CustomFieldDataService $customFieldService,
        AccountAdapter         $accountAdapter,
        AccountAclService      $accountAclService,
        CryptInterface         $crypt
    ) {
        parent::__construct($application, $router, $apiService, $acl, $accountPresetService, $accountService, $customFieldService, $accountAdapter, $accountAclService);

        $this->crypt = $crypt;
    }

    /**
     * viewPassAction
     */
    public function viewPassAction(): ApiResponse
    {
        $this->setupApi(AclActionsInterface::ACCOUNT_VIEW_PASS);

        $id = $this->apiService->getParamInt('id', true);

        // Authorise before the password is decrypted or the counter moves.
        $this->checkAccountAccess(
            AclActionsInterface::ACCOUNT_VIEW_PASS,
            $this->accountService->withUserGroups(
                $this->accountService->withUsers(
                    new AccountEnrichedDto($this->accountService->getByIdEnriched($id))
                )
            )
        );

        $accountPassData = $this->accountService->getPasswordForId($id);
        $parentId = $accountPassData->getParentId() ?? 0;

        // A linked account has the password of the one it is linked to, as the web shows it. Its own
        // is the one it had before. Reading the other asks for access to it too.
        if ($parentId > 0) {
            $accountPassData = $this->accountService->getPasswordForId($parentId);
        }

        $password = $this->crypt->decrypt(
            $accountPassData->getPass() ?? '',
            $accountPassData->getKey() ?? '',
            $this->apiService->getMasterPass()
        );

        $this->accountService->incrementDecryptCounter($id);

        $accountDetails = $this->accountService->getByIdEnriched($id);

        $this->eventDispatcher->notify(new Event(
            'show.account.pass',
            $this,
            EventMessage::build()
                    ->addDescription(__u('Password viewed'))
                    ->addDetail(__u('Name'), $accountDetails->getName())
                    ->addDetail(__u('Client'), $accountDetails->getClientName())
                    ->addDetail('ID', $id)
        ));

        return ApiResponse::makeSuccess(["password" => Surrogates::join($password)]);
    }
}
