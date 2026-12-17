<?php

declare(strict_types=1);
/**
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

namespace SP\Application\Account\Services;

use SP\Domain\Account\Models\PublicLink as PublicLinkModel;
use SP\Domain\Account\Ports\PublicLinkRepository;
use SP\Application\Application;
use SP\Domain\Account\Adapters\AccountPassItemWithIdAndName as AccountPassItemWithIdAndNameModel;
use SP\Domain\Account\Dtos\AccountCreateDto;
use SP\Domain\Account\Dtos\AccountEnrichedDto;
use SP\Domain\Account\Dtos\AccountHistoryCreateDto;
use SP\Domain\Account\Dtos\AccountHistoryDto;
use SP\Domain\Account\Dtos\AccountUpdateBulkDto;
use SP\Domain\Account\Dtos\AccountUpdateDto;
use SP\Domain\Account\Dtos\EncryptedPassword;
use SP\Domain\Account\Models\Account as AccountModel;
use SP\Domain\Account\Models\AccountSearchView as AccountSearchViewModel;
use SP\Domain\Account\Models\AccountView;
use SP\Application\Account\Ports\AccountCryptService;
use SP\Application\Account\Ports\AccountHistoryService;
use SP\Application\Account\Ports\AccountItemsService;
use SP\Application\Account\Ports\AccountPresetService;
use SP\Domain\Account\Ports\AccountRepository;
use SP\Application\Account\Ports\AccountService;
use SP\Domain\Account\Ports\AccountToTagRepository;
use SP\Domain\Account\Ports\AccountToUserGroupRepository;
use SP\Domain\Account\Ports\AccountToUserRepository;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Application\Config\Ports\ConfigService;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\NoSuchPropertyException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\ItemPreset\Models\AccountPrivate;
use SP\Domain\ItemPreset\Models\ItemPreset as ItemPresetModel;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Application\ItemPreset\Ports\ItemPresetService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class Account
 */
final class Account extends Service implements AccountService
{
    /**
     * @param ItemPresetService<ItemPresetModel> $itemPresetService
     * @param PublicLinkRepository<PublicLinkModel> $publicLinkRepository
     */
    public function __construct(
        Application                                   $application,
        private readonly AccountRepository            $accountRepository,
        private readonly AccountToUserGroupRepository $accountToUserGroupRepository,
        private readonly AccountToUserRepository      $accountToUserRepository,
        private readonly AccountToTagRepository       $accountToTagRepository,
        private readonly ItemPresetService $itemPresetService,
        private readonly AccountHistoryService        $accountHistoryService,
        private readonly AccountItemsService          $accountItemsService,
        private readonly AccountPresetService         $accountPresetService,
        private readonly ConfigService                $configService,
        private readonly AccountCryptService          $accountCryptService,
        private readonly PublicLinkRepository         $publicLinkRepository
    ) {
        parent::__construct($application);
    }

    /**
     * @param AccountEnrichedDto $accountEnrichedDto
     *
     * @return AccountEnrichedDto
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function withUsers(AccountEnrichedDto $accountEnrichedDto): AccountEnrichedDto
    {
        return $accountEnrichedDto->withUsers(
            $this->accountToUserRepository->getUsersByAccountId($accountEnrichedDto->getId())->getDataAsArray()
        );
    }

    /**
     * @param AccountEnrichedDto $accountEnrichedDto
     *
     * @return AccountEnrichedDto
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function withUserGroups(AccountEnrichedDto $accountEnrichedDto): AccountEnrichedDto
    {
        return $accountEnrichedDto->withUserGroups(
            $this->accountToUserGroupRepository
                ->getUserGroupsByAccountId($accountEnrichedDto->getId())
                ->getDataAsArray()
        );
    }

    /**
     * @param AccountEnrichedDto $accountEnrichedDto
     *
     * @return AccountEnrichedDto
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function withTags(AccountEnrichedDto $accountEnrichedDto): AccountEnrichedDto
    {
        return $accountEnrichedDto->withTags(
            $this->accountToTagRepository->getTagsByAccountId($accountEnrichedDto->getId())->getDataAsArray()
        );
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function incrementViewCounter(int $id): bool
    {
        return $this->accountRepository->incrementViewCounter($id)->getAffectedNumRows() === 1;
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     */
    public function incrementDecryptCounter(int $id): bool
    {
        return $this->accountRepository->incrementDecryptCounter($id)->getAffectedNumRows() === 1;
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function getPasswordForId(int $id): AccountPassItemWithIdAndNameModel
    {
        $result = $this->accountRepository->getPasswordForId($id);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('Account not found'));
        }

        return $result->getData(AccountPassItemWithIdAndNameModel::class);
    }

    /**
     * @param int $id
     *
     * @return AccountView
     * @throws SPException
     * @throws NoSuchItemException
     */
    public function getByIdEnriched(int $id): AccountView
    {
        $result = $this->accountRepository->getByIdEnriched($id);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('The account doesn\'t exist'));
        }

        return $result->getData(AccountView::class);
    }

    /**
     * The same account, but only when the signed-in user could have found it by searching.
     *
     * `getByIdEnriched()` applies no filter, on purpose: most of its callers pair it with an
     * explicit per-account ACL check. The "request modification" flow has neither, and cannot use
     * the usual check either — asking about an account you can see listed and cannot open is what
     * the feature is for, and under global search that is an account you have no relationship
     * with. The search filter is what decides listability, so it is the right bound, and it
     * withholds a private account from everybody including administrators.
     *
     * An account the user could not have listed is refused with the same "doesn't exist" as one
     * that is really absent, so the two cannot be told apart by the answer.
     *
     * @param int $id
     *
     * @return AccountView
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function getByIdEnrichedForUser(int $id): AccountView
    {
        $result = $this->accountRepository->getByIdEnrichedForUser($id);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('The account doesn\'t exist'));
        }

        return $result->getData(AccountView::class);
    }

    /**
     * Update accounts in bulk mode
     *
     * @param AccountUpdateBulkDto $accountUpdateBulkDto
     *
     * @throws ServiceException
     */
    public function updateBulk(AccountUpdateBulkDto $accountUpdateBulkDto): void
    {
        $this->accountRepository->transactionAware(
            function () use ($accountUpdateBulkDto) {
                $userData = $this->context->getUserData();
                $userProfile = $this->context->getUserProfile() ?? new ProfileData();

                $userCanChangePermissions = AccountAcl::getShowPermission($userData, $userProfile);

                foreach ($accountUpdateBulkDto->getAccountUpdateDto() as $accountId => $accountUpdateDto) {
                    $account = $this->getById($accountId);

                    $this->assertNotWithheldAsPrivate($account);

                    $changeOwner = false;
                    $changeUserGroup = false;

                    if ($userCanChangePermissions) {
                        $changeOwner = $this->userCanChangeOwner($userData, $userProfile, $account);
                        $changeUserGroup = $this->userCanChangeGroup($userData, $userProfile, $account);
                    }

                    $this->addHistoryFor($account);

                    if ($accountUpdateDto->userEditId === null) {
                        $accountUpdateDto = $accountUpdateDto->mutate(['userEditId' => $userData->id]);
                    }

                    $this->accountRepository->updateBulk(
                        $accountId,
                        AccountModel::update($accountUpdateDto),
                        $changeOwner,
                        $changeUserGroup
                    );

                    $this->accountItemsService->updateItems($userCanChangePermissions, $accountId, $accountUpdateDto);
                }
            },
            $this
        );
    }

    /**
     * @param int $id
     *
     * @return AccountModel
     * @throws SPException
     * @throws NoSuchItemException
     */
    public function getById(int $id): AccountModel
    {
        $result = $this->accountRepository->getById($id);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('The account doesn\'t exist'));
        }

        return $result->getData(AccountModel::class);
    }

    /**
     * @param UserDto $userData
     * @param ProfileData $userProfile
     * @param AccountModel $account
     *
     * @return bool
     */
    /**
     * Whether the signed-in user may mark an account owned by `$ownerId` / `$groupId` private to its
     * owner and to its group — the one definition every write asks.
     *
     * Only an application administrator may, or the owner whose profile holds `isAccPrivate()` (the
     * main group, `isAccPrivateGroup()`). Both flags only ever *withhold* an account, so this is not
     * a way to reach anything; it is a way to hide one, or to stop hiding one, without the
     * permission that governs it — and `AccountAcl` tests privacy before the administrator branch,
     * so a private account disappears for account administrators as well.
     *
     * It used to be decided in `AccountForm`, which only the web reaches: `POST account/create` and
     * `account/edit` on the API put the caller's `private` / `privateGroup` straight into the row.
     *
     * @return array{0: bool, 1: bool} May be private, may be private to the group
     */
    private function privacyAllowedFor(?int $ownerId, ?int $groupId): array
    {
        $userData = $this->context->getUserData();
        $userProfile = $this->context->getUserProfile() ?? new ProfileData();

        return [
            $userData->isAdminApp || ($userProfile->isAccPrivate() && $ownerId === $userData->id),
            $userData->isAdminApp
            || ($userProfile->isAccPrivateGroup() && $groupId === $userData->userGroupId),
        ];
    }

    /**
     * The privacy flags a create or an edit may write, for the account's effective owner and group.
     *
     * @template T of AccountCreateDto|AccountUpdateDto
     * @param T $dto
     *
     * @return T
     */
    private function constrainAccountPrivacy(
        AccountCreateDto|AccountUpdateDto|AccountHistoryDto $dto,
        ?int $ownerId,
        ?int $groupId,
        ?AccountModel $stored = null
    ): AccountCreateDto|AccountUpdateDto|AccountHistoryDto {
        [$mayBePrivate, $mayBePrivateGroup] = $this->privacyAllowedFor($ownerId, $groupId);

        // Whoever may not set a flag may not clear it either: the account keeps the one it has, and
        // a new account has none. Clearing it here showed a private account to everybody it was
        // shared with as soon as somebody without the permission edited it.
        if (!$mayBePrivate || $dto->isPrivate === null) {
            $dto = $dto->withPrivate((bool)$stored?->getIsPrivate());
        }

        if (!$mayBePrivateGroup || $dto->isPrivateGroup === null) {
            $dto = $dto->withPrivateGroup((bool)$stored?->getIsPrivateGroup());
        }

        return $dto;
    }

    protected function userCanChangeOwner(
        UserDto $userData,
        ProfileData  $userProfile,
        AccountModel $account
    ): bool {
        return $userData->isAdminApp || $userData->isAdminAcc
               || ($userProfile->isAccPermission() && $userData->id === $account->getUserId());
    }

    /**
     * @param UserDto $userDto
     * @param ProfileData $userProfile
     * @param AccountModel $account
     *
     * @return bool
     */
    protected function userCanChangeGroup(
        UserDto $userDto,
        ProfileData  $userProfile,
        AccountModel $account
    ): bool {
        return $this->userCanChangeOwner($userDto, $userProfile, $account)
               || ($userProfile->isAccPermission() && $userDto->userGroupId === $account->getUserGroupId());
    }

    /**
     * @throws NoSuchItemException
     * @throws QueryException
     * @throws ServiceException
     * @throws ConstraintException
     * @throws SPException
     */
    private function addHistory(int $accountId, bool $isDelete = false): void
    {
        $this->addHistoryFor($this->getById($accountId), $isDelete);
    }

    /**
     * Records the account as it stands, from a copy the caller has already read
     *
     * @throws SPException
     * @throws ServiceException
     */
    private function addHistoryFor(AccountModel $account, bool $isDelete = false): void
    {
        $this->accountHistoryService->create(
            new AccountHistoryCreateDto(
                $account,
                !$isDelete,
                $isDelete,
                $this->configService->getByParam('masterPwd')
            )
        );
    }

    /**
     * @param AccountCreateDto $accountCreateDto
     *
     * @return int
     * @throws ServiceException
     */
    public function create(AccountCreateDto $accountCreateDto): int
    {
        return $this->accountRepository->transactionAware(
            function () use ($accountCreateDto) {
                $userData = $this->context->getUserData();

                $userCanChangePermissions =
                    AccountAcl::getShowPermission($userData, $this->context->getUserProfile());

                if (!$userCanChangePermissions) {
                    $accountCreateDto = Account::buildWithUserData($userData, $accountCreateDto);
                }

                if ($accountCreateDto->userGroupId === null) {
                    $accountCreateDto = $accountCreateDto->withUserGroupId($userData->userGroupId ?? 0);
                }

                if ($accountCreateDto->userId === null) {
                    $accountCreateDto = $accountCreateDto->withUserId($userData->id ?? 0);
                }

                $accountCreateDto = $accountCreateDto->withEncryptedPassword(
                    // None for a linked account, as the form asks for no password then
                    $this->accountCryptService->getPasswordEncrypted($accountCreateDto->pass ?? '')
                );

                $accountCreateDto = $this->constrainAccountPrivacy(
                    $accountCreateDto,
                    $accountCreateDto->userId,
                    $accountCreateDto->userGroupId
                );
                $accountCreateDto = $this->setPresetPrivate(
                    $accountCreateDto,
                    $accountCreateDto->userId,
                    $accountCreateDto->userGroupId
                );

                $accountId = $this->accountRepository->create(AccountModel::create($accountCreateDto))->getLastId();

                $this->accountItemsService->addItems($userCanChangePermissions, $accountId, $accountCreateDto);

                $this->accountPresetService->addPresetPermissions($accountId);

                return $accountId;
            },
            $this
        );
    }

    /**
     * @param UserDto $userData
     * @param AccountCreateDto $accountCreateDto
     *
     * @return AccountCreateDto
     * @throws SPException
     */
    private static function buildWithUserData(
        UserDto $userData,
        AccountCreateDto $accountCreateDto
    ): AccountCreateDto {
        return $accountCreateDto->withUserGroupId($userData->userGroupId)->withUserId($userData->id);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws NoSuchPropertyException
     * @throws NoSuchItemException
     * @throws SPException
     */
    private function setPresetPrivate(
        AccountCreateDto|AccountUpdateDto $accountDto,
        ?int $ownerId,
        ?int $groupId
    ): AccountCreateDto|AccountUpdateDto {
        $userDto = $this->context->getUserData();
        $itemPreset = $this->itemPresetService->getForCurrentUser(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE);

        if ($itemPreset !== null && $itemPreset->getFixed()) {
            $accountPrivate = $itemPreset->hydrate(AccountPrivate::class);

            if ($accountPrivate !== null) {
                // The preset is for the accounts of who has it. One that belongs to somebody else is
                // left as it was asked for, or saving it would make it visible to everybody.
                if ($userDto->id === $ownerId) {
                    $accountDto = $accountDto->withPrivate($accountPrivate->isPrivateUser());
                }

                if ($userDto->userGroupId === $groupId) {
                    $accountDto = $accountDto->withPrivateGroup($accountPrivate->isPrivateGroup());
                }
            }
        }

        return $accountDto;
    }

    /**
     * Updates external items for the account
     *
     * @param int $id
     * @param AccountUpdateDto $accountUpdateDto
     *
     * @throws ServiceException
     */
    public function update(int $id, AccountUpdateDto $accountUpdateDto): void
    {
        $this->accountRepository->transactionAware(
            function () use ($id, $accountUpdateDto) {
                $userData = $this->context->getUserData();
                $userProfile = $this->context->getUserProfile() ?? new ProfileData();

                $userCanChangePermissions = AccountAcl::getShowPermission($userData, $userProfile);

                if ($userCanChangePermissions) {
                    $account = $this->getById($id);

                    $changeOwner = $this->userCanChangeOwner($userData, $userProfile, $account);
                    $changeUserGroup = $this->userCanChangeGroup($userData, $userProfile, $account);

                    if ($accountUpdateDto->userGroupId === null) {
                        $accountUpdateDto = $accountUpdateDto->mutate(
                            ['userGroupId' => $account->getUserGroupId()]
                        );
                    }

                    if ($accountUpdateDto->userId === null) {
                        $accountUpdateDto = $accountUpdateDto->mutate(
                            ['userId' => $account->getUserId()]
                        );
                    }
                } else {
                    $account = $this->getById($id);
                    $changeOwner = false;
                    $changeUserGroup = false;
                }

                // The edit form has no field for the expiry, and the API's is optional. The row is
                // written whole, so one that was not sent has to be read back or it is erased.
                if ($accountUpdateDto->passDateChange === null && $account->getPassDateChange() !== null) {
                    $accountUpdateDto = $accountUpdateDto->withPassDateChange($account->getPassDateChange());
                }

                $this->addHistory($id);

                // Decided for whoever will own the account once this is saved: an owner or group
                // the caller may not change is not changed, whatever the request said.
                $ownerId = $changeOwner ? $accountUpdateDto->userId : $account->getUserId();
                $groupId = $changeUserGroup ? $accountUpdateDto->userGroupId : $account->getUserGroupId();

                $accountUpdateDto = $this->constrainAccountPrivacy(
                    $accountUpdateDto,
                    $ownerId,
                    $groupId,
                    $account
                );
                $accountUpdateDto = $this->setPresetPrivate($accountUpdateDto, $ownerId, $groupId);

                if ($accountUpdateDto->userEditId === null) {
                    $accountUpdateDto = $accountUpdateDto->mutate(['userEditId' => $userData->id]);
                }

                // An edit whose WHERE matched nothing has saved nothing, and answering the caller
                // with success reports the edit of an account another session has since deleted as
                // done. `restoreModified()`, `updatePasswordMasterPass()`, `delete()` and
                // `deleteByIdBatch()` all make this check; `update()` and `editPassword()` were the
                // two writes in this file that threw the count away.
                //
                // `addHistory()` above reads the account and throws for one that is already gone,
                // so this is the window between that read and this write — both inside the same
                // transaction, and the update takes the latest committed row, so a delete that
                // landed in between matches nothing here. The connection sets FOUND_ROWS, so a save
                // that alters no field still matches its row and is not mistaken for a missing one.
                $result = $this->accountRepository->update(
                    $id,
                    AccountModel::update($accountUpdateDto),
                    $changeOwner,
                    $changeUserGroup
                );

                if ($result->getAffectedNumRows() === 0) {
                    throw new NoSuchItemException(__u('Account not found'));
                }

                $this->accountItemsService->updateItems($userCanChangePermissions, $id, $accountUpdateDto);

                $this->accountPresetService->addPresetPermissions($id);
            },
            $this
        );
    }

    /**
     * @param int $id
     * @param AccountUpdateDto $accountUpdateDto
     *
     * @throws ServiceException
     */
    public function editPassword(int $id, AccountUpdateDto $accountUpdateDto): void
    {
        $this->accountRepository->transactionAware(
            function () use ($id, $accountUpdateDto) {
                $account = $this->getById($id);

                $this->addHistoryFor($account);

                if ($accountUpdateDto->userEditId === null) {
                    $accountUpdateDto = $accountUpdateDto->mutate(['userEditId' => $this->context->getUserData()->id]);
                }

                // As in update(): the form has no field for the expiry while it is turned off. One that
                // is already past was the old password's, and the new one would be born expired.
                if ($accountUpdateDto->passDateChange === null && $account->getPassDateChange() > time()) {
                    $accountUpdateDto = $accountUpdateDto->withPassDateChange($account->getPassDateChange());
                }

                $encryptedPassword = $this->accountCryptService->getPasswordEncrypted($accountUpdateDto->pass);

                // As in update() above: without this, changing the password of an account that has
                // just been deleted comes back as saved.
                $result = $this->accountRepository->editPassword(
                    $id,
                    AccountModel::updatePassword($accountUpdateDto->withEncryptedPassword($encryptedPassword))
                );

                if ($result->getAffectedNumRows() === 0) {
                    throw new NoSuchItemException(__u('Account not found'));
                }
            },
            $this
        );
    }

    /**
     * Updates an already encrypted password data from a master password changing action
     *
     * @param int $id
     * @param EncryptedPassword $encryptedPassword
     *
     * @return void
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    public function updatePasswordMasterPass(int $id, EncryptedPassword $encryptedPassword): void
    {
        $result = $this->accountRepository->updatePassword($id, $encryptedPassword);

        if ($result->getAffectedNumRows() === 0) {
            throw new ServiceException(__u('Error while updating the password'));
        }
    }

    /**
     * @param AccountHistoryDto $dto
     *
     * @throws ServiceException
     */
    public function restoreModified(AccountHistoryDto $dto): void
    {
        $this->accountRepository->transactionAware(
            function () use ($dto) {
                $userData = $this->context->getUserData();
                $userProfile = $this->context->getUserProfile() ?? new ProfileData();

                // Who owns the account, and which group it belongs to, are decided by the same two
                // checks an ordinary edit makes — not by what the historical row happened to say.
                //
                // A restore writes every column of the snapshot back, and these two were among
                // them, so restoring an old version silently reverted the owner and the group.
                // Those are what AccountAcl compares the signed-in user against, so it changes who
                // can see the account; and the door needs only ACCOUNT_EDIT_RESTORE, which
                // AccountPermission buckets with plain edit — so anybody the account is shared
                // with for editing could hand it back to a previous owner, which is exactly what
                // userCanChangeOwner() exists to refuse them on the edit screen.
                $changeOwner = false;
                $changeUserGroup = false;

                // A private account does not exist for anybody but its owner, here as everywhere.
                // The history manager restores by id, and reached one without this.
                $account = $this->getById($dto->accountId);
                $this->assertNotWithheldAsPrivate($account);

                if (AccountAcl::getShowPermission($userData, $userProfile)) {
                    $changeOwner = $this->userCanChangeOwner($userData, $userProfile, $account);
                    $changeUserGroup = $this->userCanChangeGroup($userData, $userProfile, $account);
                }

                // And the two privacy flags, which are the same question asked about a different
                // pair of columns and were still being taken from the snapshot.
                //
                // `privacyAllowedFor()` decides this for a create or an edit: only an application
                // administrator, or the owner holding `isAccPrivate()` (the group holding
                // `isAccPrivateGroup()`), may set them. Nothing re-applied it on the
                // way back from a history row, so a restore let anybody with edit rights mark an
                // account private — and `AccountAcl` tests privacy *before* the administrator
                // branch, so a private account disappears for account administrators too — or strip
                // the privacy from one that had it.
                $dto = $this->constrainAccountPrivacy(
                    $dto,
                    $changeOwner ? $dto->userId : $account->getUserId(),
                    $changeUserGroup ? $dto->userGroupId : $account->getUserGroupId(),
                    $account
                );

                $this->addHistoryFor($account);

                $result = $this->accountRepository->restoreModified(
                    $dto->accountId,
                    AccountModel::restoreModified($dto, $userData->id ?? 0),
                    $changeOwner,
                    $changeUserGroup
                );

                if ($result->getAffectedNumRows() === 0) {
                    throw new ServiceException(__u('Error on restoring the account'));
                }
            },
            $this
        );
    }

    /**
     * @param AccountHistoryDto $accountHistoryDto
     *
     * @return void
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    public function restoreRemoved(AccountHistoryDto $accountHistoryDto): void
    {
        $result = $this->accountRepository->createRemoved(
            AccountModel::restoreRemoved($accountHistoryDto, $this->context->getUserData()->id ?? 0)
        );

        if ($result->getAffectedNumRows() === 0) {
            throw new ServiceException(__u('Error on restoring the account'));
        }
    }

    /**
     * Refuse an account that is private to somebody else, answering as if it did not exist.
     *
     * The same rule `AccountAcl::isWithheldAsPrivate()` applies and `AccountFilter::buildFilterPrivate()`
     * writes as SQL: `isPrivate` withholds an account from everybody but its owner, `isPrivateGroup`
     * from everybody outside its group — application administrators included. The account
     * manager's grid applies it, so a private account is not listed there, but its delete and bulk
     * edit took whatever ids were posted and acted on them: a holder of `mgmAccounts` could delete,
     * or overwrite the client, category, tags and expiry of, an account nobody but its owner can
     * reach anywhere else. The answer is "not found" for the same reason the grid leaves it out.
     *
     * @throws NoSuchItemException
     * @throws SPException
     */
    private function assertNotWithheldAsPrivate(AccountModel $account): void
    {
        $userData = $this->context->getUserData();

        if (($account->getIsPrivate() && $account->getUserId() !== $userData->id)
            || ($account->getIsPrivateGroup() && $account->getUserGroupId() !== $userData->userGroupId)
        ) {
            throw new NoSuchItemException(__u('The account doesn\'t exist'));
        }
    }

    /**
     * @throws ServiceException
     */
    public function delete(int $id): AccountService
    {
        $this->accountRepository->transactionAware(
            function () use ($id) {
                $account = $this->getById($id);

                $this->assertNotWithheldAsPrivate($account);
                $this->addHistoryFor($account, true);

                if ($this->accountRepository->delete($id)->getAffectedNumRows() === 0) {
                    throw new NoSuchItemException(__u('Account not found'));
                }

                // Nothing lists a link without its account, and the user who made it could not be
                // deleted because of it.
                $this->publicLinkRepository->deleteByAccountIds([$id]);
            },
            $this
        );

        return $this;
    }

    /**
     * @param int[] $ids
     *
     * @throws SPException
     * @throws ServiceException
     */
    public function deleteByIdBatch(array $ids): void
    {
        $this->accountRepository->transactionAware(function () use ($ids) {
            // The same history delete() writes, for every account in the selection. Without it,
            // deleting accounts one at a time left each one restorable through restoreRemoved()
            // while deleting the same accounts as a selection destroyed them outright — the same
            // action, recoverable or not depending only on how many were ticked.
            foreach ($ids as $id) {
                $account = $this->getById((int)$id);

                $this->assertNotWithheldAsPrivate($account);
                $this->addHistoryFor($account, true);
            }

            $affectedNumRows = $this->accountRepository->deleteByIdBatch($ids)->getAffectedNumRows();

            // Compared against the selection, as every other batch delete does: an account removed
            // by somebody else between the reads above and this statement would otherwise be
            // reported as deleted here, with a history entry already written for it. Throwing
            // inside the transaction rolls those entries back with the delete.
            if ($affectedNumRows !== count($ids)) {
                throw ServiceException::error(__u('Error while deleting the accounts'));
            }

            $this->publicLinkRepository->deleteByAccountIds($ids);
        }, $this);
    }

    /**
     * @param int|null $id
     *
     * @return Simple[]
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function getForUser(?int $id = null): array
    {
        return $this->accountRepository->getForUser($id)->getDataAsArray();
    }

    /**
     * @param int $id
     *
     * @return Simple[]
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function getLinked(int $id): array
    {
        return $this->accountRepository->getLinked($id)->getDataAsArray();
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function getPasswordHistoryForId(int $id): AccountPassItemWithIdAndNameModel
    {
        $result = $this->accountRepository->getPasswordHistoryForId($id);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('The account doesn\'t exist'));
        }

        return $result->getData(AccountPassItemWithIdAndNameModel::class);
    }

    /**
     * @return AccountModel[]
     */
    public function getAllBasic(): array
    {
        return $this->accountRepository->getAll()->getDataAsArray();
    }

    /**
     * @param ItemSearchDto $itemSearchData
     *
     * @return QueryResult<AccountSearchViewModel>
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        return $this->accountRepository->search($itemSearchData);
    }

    /**
     * Return the total number of accounts
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function getTotalNumAccounts(): int
    {
        $data = $this->accountRepository->getTotalNumAccounts()->getData(Simple::class);

        return (int)($data['num'] ?? 0);
    }

    /**
     * Get the data for an account.
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function getDataForLink(int $id): Simple
    {
        $result = $this->accountRepository->getDataForLink($id);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('The account doesn\'t exist'));
        }

        return $result->getData(Simple::class);
    }

    /**
     * Get the password-related data for all accounts.
     *
     * @return AccountModel[]
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function getAccountsPassData(): array
    {
        return $this->accountRepository->getAccountsPassData()->getDataAsArray(AccountModel::class);
    }
}
