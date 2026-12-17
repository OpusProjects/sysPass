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

use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Infrastructure\Bootstrap\Router;
use SP\Application\Application;
use SP\Domain\Account\Dtos\AccountAclDto;
use SP\Domain\Account\Dtos\AccountEnrichedDto;
use SP\Domain\Account\Ports\AccountAdapter;
use SP\Domain\Core\Acl\AccountPermissionException;
use SP\Application\Account\Ports\AccountAclService;
use SP\Application\Account\Ports\AccountPresetService;
use SP\Application\Account\Ports\AccountService;
use SP\Application\Api\Ports\ApiService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\InvalidClassException;
use SP\Application\CustomField\Ports\CustomFieldDataService;
use SP\Domain\CustomField\Models\CustomFieldData as CustomFieldDataModel;
use SP\Infrastructure\Adapter\In\Api\Controllers\ControllerBase;
use SP\Infrastructure\Adapter\In\Api\Controllers\Help\AccountHelp;

use function SP\__u;

/**
 * Class AccountViewBase
 */
abstract class AccountBase extends ControllerBase
{
    protected AccountPresetService        $accountPresetService;
    protected AccountService          $accountService;
    /**
     * @var CustomFieldDataService<CustomFieldDataModel>
     */
    protected CustomFieldDataService $customFieldService;
    protected AccountAdapter $accountAdapter;
    protected AccountAclService $accountAclService;

    /**
     * @param CustomFieldDataService<CustomFieldDataModel> $customFieldService
     * @throws InvalidClassException
     */
    public function __construct(
        Application             $application,
        Router                   $router,
        ApiService              $apiService,
        AclInterface            $acl,
        AccountPresetService    $accountPresetService,
        AccountService          $accountService,
        CustomFieldDataService $customFieldService,
        AccountAdapter $accountAdapter,
        AccountAclService $accountAclService
    ) {
        parent::__construct($application, $router, $apiService, $acl);

        $this->accountPresetService = $accountPresetService;
        $this->accountService = $accountService;
        $this->customFieldService = $customFieldService;
        $this->accountAdapter = $accountAdapter;
        $this->accountAclService = $accountAclService;

        $this->apiService->setHelpClass(AccountHelp::class);
    }

    /**
     * Authorise the caller against this specific account.
     *
     * setupApi() only validates that the token carries the action; it says nothing about whether
     * this user may touch this account. The web controllers get that from
     * AccountHelper::checkAccess(), and without the equivalent here a token holder could read,
     * edit or delete any account by id — including other users' private ones.
     *
     * @throws AccountPermissionException
     * @throws ConstraintException
     * @throws QueryException
     */
    final protected function checkAccountAccess(int $actionId, AccountEnrichedDto $accountEnrichedDto): void
    {
        $accountPermission = $this->accountAclService->getAcl(
            $actionId,
            AccountAclDto::makeFromAccount($accountEnrichedDto)
        );

        if ($accountPermission->checkAccountAccess($actionId) === false) {
            throw new AccountPermissionException();
        }
    }

    /**
     * The account to link to, which the caller must be able to read: its password is the one that
     * the linked account has.
     *
     * @throws ServiceException
     * @throws ValidationException
     */
    final protected function getParentId(?int $parentId, ?int $storedId = null, ?int $accountId = null): ?int
    {
        if ($parentId === null || $parentId === $storedId) {
            return $storedId;
        }

        if ($parentId > 0) {
            try {
                $parent = $this->accountService->getPasswordForId($parentId);
            } catch (NoSuchItemException $e) {
                throw ValidationException::error($e->getMessage(), 'parentId');
            }

            // Only one level is followed, so the password would be an old one of that account
            if ($parent->getParentId() > 0
                || $parentId === $accountId
                || ($accountId !== null && $this->accountService->getLinked($accountId) !== [])
            ) {
                throw ValidationException::error(__u('Wrong parameters'), 'parentId');
            }
        }

        return $parentId;
    }
}
