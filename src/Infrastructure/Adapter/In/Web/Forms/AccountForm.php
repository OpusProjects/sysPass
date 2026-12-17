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

namespace SP\Infrastructure\Adapter\In\Web\Forms;

use SP\Domain\Common\Providers\Surrogates;
use SP\Application\Application;
use SP\Domain\Account\Dtos\AccountCreateDto;
use SP\Domain\Account\Dtos\AccountDto;
use SP\Domain\Account\Dtos\AccountUpdateDto;
use SP\Application\Account\Ports\AccountPresetService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\Http\Ports\RequestService;
use SP\Infrastructure\Util\Chainable;

use function SP\__u;

/**
 * Class AccountForm
 */
final class AccountForm extends FormBase implements FormInterface
{
    private null|AccountCreateDto|AccountUpdateDto $accountDto = null;

    public function __construct(
        Application                           $application,
        RequestService                        $request,
        private readonly AccountPresetService $accountPresetService,
        ?int                                  $itemId = null
    ) {
        parent::__construct($application, $request, $itemId);
    }

    /**
     * Validate the form
     *
     * @param int $action
     * @param int|null $id
     *
     * @return FormInterface
     * @throws ValidationException
     */
    public function validateFor(int $action, ?int $id = null): FormInterface
    {
        if ($id !== null) {
            $this->itemId = $id;
        }

        $chain = new Chainable(fn() => $this->analyzeRequestData(), $this);

        $this->accountDto = match ($action) {
            AclActionsInterface::ACCOUNT_EDIT_PASS =>
            $chain->next(fn(AccountDto $dto) => $this->checkPassword($dto))
                  ->next(fn(AccountDto $dto) => $this->analyzePasswordExpiry($dto))
                  ->next(
                      fn(AccountDto $dto) => $this->accountPresetService->checkPasswordPreset(
                          $dto
                      )
                  )
                  ->resolve(),
            AclActionsInterface::ACCOUNT_EDIT =>
            $chain->next(fn(AccountDto $dto) => $this->analyzeItems($dto))
                  ->next(fn(AccountDto $dto) => $this->checkCommon($dto))
                  // The expiry only, not the whole preset check: an edit carries no password, and
                  // validating one against the policy would refuse every edit. The lifetime a
                  // fixed preset sets is a maximum, and the form offers the field.
                  ->next(fn(AccountDto $dto) => $this->accountPresetService->checkPasswordExpiry($dto))
                  ->resolve(),
            AclActionsInterface::ACCOUNT_CREATE,
            AclActionsInterface::ACCOUNT_COPY =>
            $chain->next(fn(AccountDto $dto) => $this->analyzeItems($dto, true))
                  ->next(fn(AccountDto $dto) => $this->checkCommon($dto))
                  ->next(fn(AccountDto $dto) => $this->checkPassword($dto))
                  ->next(
                      fn(AccountDto $dto) => $this->accountPresetService->checkPasswordPreset(
                          $dto
                      )
                  )
                  ->resolve(),
            AclActionsInterface::ACCOUNTMGR_BULK_EDIT =>
            $chain->next(fn(AccountDto $dto) => $this->analyzeItems($dto))
                  ->next(fn(AccountDto $dto) => $this->analyzeBulkEdit($dto))
                  // Bulk edit writes passDateChange for every account in the selection.
                  ->next(fn(AccountDto $dto) => $this->accountPresetService->checkPasswordExpiry($dto))
                  ->resolve(),
            // Guard the public FormInterface contract: an unexpected action must fail as a
            // handled validation error, not an \UnhandledMatchError (a 500 for the client).
            default => throw new ValidationException(__u('Invalid action'))
        };

        return $this;
    }

    /**
     * Analyze the HTTP request data
     *
     * @return AccountCreateDto|AccountUpdateDto
     * @throws SPException
     */
    private function analyzeRequestData(): AccountCreateDto|AccountUpdateDto
    {
        $properties = [
            'name' => $this->request->analyzeString('name'),
            'login' => $this->request->analyzeString('login'),
            'clientId' => $this->request->analyzeInt('client_id'),
            'categoryId' => $this->request->analyzeInt('category_id'),
            'pass' => $this->readPassword('password'),
            // No default: an owner the form leaves blank is "no change" in an edit, and the service
            // gives a new account to whoever creates it. Defaulting to the signed-in user here
            // made them the owner of every account in a bulk edit.
            'userId' => $this->request->analyzeInt('owner_id'),
            'url' => $this->request->analyzeString('url'),
            'notes' => $this->request->analyzeUnsafeString('notes'),
            // Keyed by the DTO's own property names: Dto::fromArray() matches constructor
            // parameters, so 'private'/'privateGroup' matched nothing and both flags arrived null
            // — every account was stored with the privacy the form asked for silently dropped.
            'isPrivate' => (int)$this->request->analyzeBool('private_enabled', false),
            'isPrivateGroup' => (int)$this->request->analyzeBool('private_group_enabled', false),
            'passDateChange' => $this->request->analyzeInt('password_date_expire_unix'),
            'parentId' => $this->request->analyzeInt('parent_account_id'),
            'userGroupId' => $this->request->analyzeInt('main_usergroup_id'),
        ];

        return $this->itemId === null ? AccountCreateDto::fromArray($properties) : AccountUpdateDto::fromArray(
            $properties
        );
    }

    /**
     * A password as it was typed
     */
    private function readPassword(string $param): ?string
    {
        $password = $this->request->analyzeEncrypted($param);

        return $password === null ? null : Surrogates::join($password);
    }

    /**
     * Tell an expiry that was cleared from one that was not asked for
     *
     * The field is not shown while expiration is turned off, and the stored expiry is kept then.
     * Shown and left blank, it means that the password does not expire.
     */
    private function analyzePasswordExpiry(AccountDto $accountDto): AccountDto
    {
        if ($accountDto->passDateChange === null
            && $this->request->analyzeString('password_date_expire_unix') !== null
        ) {
            return $accountDto->withPassDateChange(0);
        }

        return $accountDto;
    }

    /**
     * @throws ValidationException
     */
    private function checkPassword(AccountDto $accountDto): AccountDto
    {
        if ($accountDto->parentId > 0) {
            return $accountDto;
        }

        // Not a falsy one: "0" is a password.
        if ($accountDto->pass === null || $accountDto->pass === '') {
            throw new ValidationException(__u('A key is needed'));
        }

        if ($this->readPassword('password_repeat') !== $accountDto->pass) {
            throw new ValidationException(__u('Passwords do not match'));
        }

        return $accountDto;
    }

    /**
     * Reads the people, the groups and the tags of the account
     *
     * The form says which of the lists were touched, so that the others are left as they are. A new
     * account has nothing to leave: the people a preset had put in the form were lost unless
     * somebody touched the list too.
     *
     * @throws SPException
     */
    private function analyzeItems(AccountDto $accountDto, bool $isNew = false): AccountDto
    {
        if ($isNew || $this->request->analyzeInt('other_users_view_update') === 1) {
            $accountDto = $accountDto->withUsersView($this->request->analyzeArray('other_users_view', null, []));
        }

        if ($isNew || $this->request->analyzeInt('other_users_edit_update') === 1) {
            $accountDto = $accountDto->withUsersEdit($this->request->analyzeArray('other_users_edit', null, []));
        }

        if ($isNew || $this->request->analyzeInt('other_usergroups_view_update') === 1) {
            $accountDto =
                $accountDto->withUserGroupsView($this->request->analyzeArray('other_usergroups_view', null, []));
        }

        if ($isNew || $this->request->analyzeInt('other_usergroups_edit_update') === 1) {
            $accountDto =
                $accountDto->withUserGroupsEdit($this->request->analyzeArray('other_usergroups_edit', null, []));
        }

        if ($isNew || $this->request->analyzeInt('tags_update') === 1) {
            $accountDto = $accountDto->withTags($this->request->analyzeArray('tags', null, []));
        }

        return $accountDto;
    }

    /**
     * @throws ValidationException
     */
    private function checkCommon(AccountDto $accountDto): AccountDto
    {
        if (!$accountDto->name) {
            throw new ValidationException(__u('An account name needed'));
        }

        if (!$accountDto->clientId) {
            throw new ValidationException(__u('A client is needed'));
        }

        if (!$accountDto->categoryId) {
            throw new ValidationException(__u('A category is needed'));
        }

        return $accountDto;
    }

    /**
     * @throws SPException
     */
    private function analyzeBulkEdit(AccountDto $accountDto): AccountDto
    {
        if ($this->request->analyzeBool('clear_permission_users_view', false)) {
            $accountDto = $accountDto->withUsersView([]);
        }

        if ($this->request->analyzeBool('clear_permission_users_edit', false)) {
            $accountDto = $accountDto->withUsersEdit([]);
        }

        if ($this->request->analyzeBool('clear_permission_usergroups_view', false)) {
            $accountDto = $accountDto->withUserGroupsView([]);
        }

        if ($this->request->analyzeBool('clear_permission_usergroups_edit', false)) {
            $accountDto = $accountDto->withUserGroupsEdit([]);
        }

        return $accountDto;
    }

    public function getItemData(): AccountCreateDto|AccountUpdateDto|null
    {
        return $this->accountDto;
    }
}
