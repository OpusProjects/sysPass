<?php

declare(strict_types=1);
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

namespace SP\Tests\Unit\Application\Account\Services;

use SP\Domain\Account\Dtos\AccountCreateDto;
use PHPUnit\Framework\Attributes\TestWith;
use SP\Domain\Account\Ports\PublicLinkRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Account\Adapters\AccountPassItemWithIdAndName;
use SP\Domain\Account\Dtos\AccountHistoryCreateDto;
use SP\Domain\Account\Dtos\AccountUpdateBulkDto;
use SP\Domain\Account\Dtos\AccountUpdateDto;
use SP\Domain\Account\Dtos\EncryptedPassword;
use SP\Domain\Account\Models\Account as AccountModel;
use SP\Application\Account\Ports\AccountCryptService;
use SP\Application\Account\Ports\AccountHistoryService;
use SP\Application\Account\Ports\AccountItemsService;
use SP\Application\Account\Ports\AccountPresetService;
use SP\Domain\Account\Ports\AccountRepository;
use SP\Domain\Account\Ports\AccountToTagRepository;
use SP\Domain\Account\Ports\AccountToUserGroupRepository;
use SP\Domain\Account\Ports\AccountToUserRepository;
use SP\Application\Account\Services\Account;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Common\Services\ServiceException;
use SP\Application\Config\Ports\ConfigService;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\ItemPreset\Models\AccountPrivate;
use SP\Domain\ItemPreset\Models\ItemPreset;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Application\ItemPreset\Ports\ItemPresetService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Tests\Support\Generators\AccountDataGenerator;
use SP\Tests\Support\Generators\ItemSearchDataGenerator;
use SP\Tests\Support\Generators\UserDataGenerator;
use SP\Tests\Support\Stubs\AccountRepositoryStub;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class AccountServiceTest
 *
 */
#[Group('unitary')]
#[AllowMockObjectsWithoutExpectations]
class AccountTest extends UnitaryTestCase
{
    private AccountRepository|MockObject $accountRepository;
    private AccountToUserGroupRepository|MockObject $accountToUserGroupRepository;
    private AccountToUserRepository|MockObject $accountToUserRepository;
    private AccountToTagRepository|MockObject $accountToTagRepository;
    private ItemPresetService|MockObject $itemPresetService;
    private AccountHistoryService|MockObject $accountHistoryService;
    private ConfigService|MockObject $configService;
    private AccountCryptService|MockObject $accountCryptService;
    private AccountPresetService|MockObject $accountPresetService;
    private AccountItemsService|MockObject $accountItemsService;
    private PublicLinkRepository|MockObject $publicLinkRepository;
    private Account $account;

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdate()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto();

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()->buildUserData()->mutate(['isAdminApp' => true])
            )
        );

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountHistoryService->expects(self::once())->method('create');
        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn(null);
        $this->accountRepository->expects(self::exactly(2))->method('getById')
                                ->with($id)
                                ->willReturn(new QueryResult([$accountDataGenerator->buildAccount()]));
        $this->accountRepository->expects(self::once())->method('update')
            ->with($id, AccountModel::update($accountUpdateDto), true, true)
            ->willReturn(new QueryResult(null, 1));
        $this->accountItemsService->expects(self::once())->method('updateItems')
                                  ->with(true, $id, $accountUpdateDto);
        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateUserCannotChangePermissionsWithoutPermission()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto();

        // Nobody signed in here may mark an account private, so whatever the request carried, the
        // account is written with both flags off.
        $expectedDto = $accountUpdateDto->withPrivate(false)->withPrivateGroup(false);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(['isAdminApp' => false, 'isAdminAcc' => false])
            )
        );

        $this->context->setUserProfile(new ProfileData(['accPermission' => false]));

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountHistoryService->expects(self::once())->method('create');
        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn(null);
        // Once for the history, once to know who owns the account the flags are decided for.
        $this->accountRepository->expects(self::exactly(2))->method('getById')
                                ->with($id)
                                ->willReturn(new QueryResult([$accountDataGenerator->buildAccount()]));
        $this->accountRepository->expects(self::once())->method('update')
            ->with($id, AccountModel::update($expectedDto), false, false)
            ->willReturn(new QueryResult(null, 1));
        $this->accountItemsService->expects(self::once())->method('updateItems')
                                  ->with(false, $id, $expectedDto);
        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * An owner whose profile may mark accounts private keeps the flags they asked for.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateKeepsPrivacyAskedForByAnOwnerWithThePermission()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $userData = UserDto::fromModel(
            UserDataGenerator::factory()->buildUserData()->mutate(['isAdminApp' => false, 'isAdminAcc' => false])
        );

        $this->context->setUserData($userData);
        $this->context->setUserProfile(new ProfileData(['accPrivate' => true, 'accPrivateGroup' => true]));

        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto()->withPrivate(true)->withPrivateGroup(true);
        $stored = $accountDataGenerator->buildAccount()->mutate(
            ['userId' => $userData->id, 'userGroupId' => $userData->userGroupId]
        );

        $this->configService->method('getByParam')->willReturn(self::$faker->password());
        $this->itemPresetService->method('getForCurrentUser')->willReturn(null);
        $this->accountRepository->method('getById')->willReturn(new QueryResult([$stored]));
        $this->accountRepository->expects(self::once())->method('update')
            ->with(
                $id,
                self::callback(
                    static fn(AccountModel $account) => $account->getIsPrivate() === 1
                                                         && $account->getIsPrivateGroup() === 1
                ),
                false,
                false
            )
            ->willReturn(new QueryResult(null, 1));

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * The flags are decided for whoever owns the account once it is saved. A caller who may not
     * change the owner does not become it by naming themselves in the request, so the permission to
     * make one's *own* accounts private does not reach somebody else's — which the API's
     * `account/edit` allowed, since it carried `private` / `privateGroup` straight into the row.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdatePrivacyIsDecidedForTheStoredOwnerNotTheOneRequested()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $userData = UserDto::fromModel(
            UserDataGenerator::factory()->buildUserData()->mutate(['isAdminApp' => false, 'isAdminAcc' => false])
        );

        $this->context->setUserData($userData);
        $this->context->setUserProfile(new ProfileData(['accPrivate' => true, 'accPrivateGroup' => true]));

        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto()
                                                 ->withUserId($userData->id)
                                                 ->withUserGroupId($userData->userGroupId)
                                                 ->withPrivate(true)
                                                 ->withPrivateGroup(true);
        $stored = $accountDataGenerator->buildAccount()->mutate(
            ['userId' => $userData->id + 1, 'userGroupId' => $userData->userGroupId + 1]
        );

        $this->configService->method('getByParam')->willReturn(self::$faker->password());
        $this->itemPresetService->method('getForCurrentUser')->willReturn(null);
        $this->accountRepository->method('getById')->willReturn(new QueryResult([$stored]));
        $this->accountRepository->expects(self::once())->method('update')
            ->with(
                $id,
                self::callback(
                    static fn(AccountModel $account) => $account->getIsPrivate() === 0
                                                         && $account->getIsPrivateGroup() === 0
                ),
                false,
                false
            )
            ->willReturn(new QueryResult(null, 1));

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateUserCanChangePermissionsWithAdminAcc()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto();

        // Nobody signed in here may mark an account private, so whatever the request carried, the
        // account is written with both flags off.
        $expectedDto = $accountUpdateDto->withPrivate(false)->withPrivateGroup(false);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(['isAdminApp' => false, 'isAdminAcc' => true])
            )
        );

        $this->context->setUserProfile(new ProfileData(['accPermission' => false]));

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountHistoryService->expects(self::once())->method('create');
        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn(null);
        $this->accountRepository->expects(self::exactly(2))->method('getById')
                                ->with($id)
                                ->willReturn(new QueryResult([$accountDataGenerator->buildAccount()]));
        $this->accountRepository->expects(self::once())->method('update')
            ->with($id, AccountModel::update($expectedDto), true, true)
            ->willReturn(new QueryResult(null, 1));
        $this->accountItemsService->expects(self::once())->method('updateItems')
                                  ->with(true, $id, $expectedDto);
        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateUserCanChangePermissionsWithProfilePermission()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto();

        // Nobody signed in here may mark an account private, so whatever the request carried, the
        // account is written with both flags off.
        $expectedDto = $accountUpdateDto->withPrivate(false)->withPrivateGroup(false);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(['isAdminApp' => false, 'isAdminAcc' => false])
            )
        );

        $this->context->setUserProfile(new ProfileData(['accPermission' => true]));

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountHistoryService->expects(self::once())->method('create');
        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn(null);
        $this->accountRepository->expects(self::exactly(2))->method('getById')
                                ->with($id)
                                ->willReturn(new QueryResult([$accountDataGenerator->buildAccount()]));
        $this->accountRepository->expects(self::once())->method('update')
            ->with($id, AccountModel::update($expectedDto), false, false)
            ->willReturn(new QueryResult(null, 1));
        $this->accountItemsService->expects(self::once())->method('updateItems')
                                  ->with(true, $id, $expectedDto);
        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateWithPresetPrivateForUser()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto()->withPrivateGroup(true);
        $itemPreset = new ItemPreset([
                                         'id' => self::$faker->randomNumber(),
                                         'type' => self::$faker->colorName(),
                                         'userId' => self::$faker->randomNumber(),
                                         'userGroupId' => self::$faker->randomNumber(),
                                         'userProfileId' => self::$faker->randomNumber(),
                                         'fixed' => 1,
                                         'priority' => self::$faker->randomNumber(),
                                         'data' => serialize(new AccountPrivate(true, true)),
                                     ]);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'id' => $accountUpdateDto->userId,
                                         'userGroupId' => $accountUpdateDto->userGroupId + 1,
                                         'isAdminApp' => true,
                                         'isAdminAcc' => false
                                     ]
                                 )
            )
        );

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountHistoryService->expects(self::once())->method('create');
        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn($itemPreset);
        $this->accountRepository->expects(self::exactly(2))->method('getById')
                                ->with($id)
                                ->willReturnOnConsecutiveCalls(
                                    new QueryResult([$accountDataGenerator->buildAccount()]),
                                    new QueryResult([$accountDataGenerator->buildAccount()]),
                                );
        $this->accountRepository->expects(self::once())->method('update')
                                ->with(
                                    $id,
                                    new Callback(function (AccountModel $account) {
                                        return $account->getIsPrivate() === 1 && $account->getIsPrivateGroup() === 1;
                                    }),
                                    true,
                                    true
                                )
            ->willReturn(new QueryResult(null, 1));
        $this->accountItemsService->expects(self::once())->method('updateItems')
                                  ->with(
                                      true,
                                      $id,
                                      $accountUpdateDto->withPrivate(true)
                                                       ->withPrivateGroup(true)
                                  );

        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateWithPresetPrivateForGroup()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto()->withPrivate(true);
        $itemPreset = new ItemPreset([
                                         'id' => self::$faker->randomNumber(),
                                         'type' => self::$faker->colorName(),
                                         'userId' => self::$faker->randomNumber(),
                                         'userGroupId' => self::$faker->randomNumber(),
                                         'userProfileId' => self::$faker->randomNumber(),
                                         'fixed' => 1,
                                         'priority' => self::$faker->randomNumber(),
                                         'data' => serialize(new AccountPrivate(true, true)),
                                     ]);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'id' => $accountUpdateDto->userId + 1,
                                         'userGroupId' => $accountUpdateDto->userGroupId,
                                         'isAdminApp' => true,
                                         'isAdminAcc' => false
                                     ]
                                 )
            )
        );

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountHistoryService->expects(self::once())->method('create');
        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn($itemPreset);
        $this->accountRepository->expects(self::exactly(2))->method('getById')
                                ->with($id)
                                ->willReturnOnConsecutiveCalls(
                                    new QueryResult([$accountDataGenerator->buildAccount()]),
                                    new QueryResult([$accountDataGenerator->buildAccount()]),
                                );
        $this->accountRepository->expects(self::once())->method('update')
                                ->with(
                                    $id,
                                    new Callback(function (AccountModel $account) {
                                        return $account->getIsPrivate() === 1 && $account->getIsPrivateGroup() === 1;
                                    }),
                                    true,
                                    true
                                )
            ->willReturn(new QueryResult(null, 1));
        $this->accountItemsService->expects(self::once())->method('updateItems')
                                  ->with(
                                      true,
                                      $id,
                                      $accountUpdateDto->withPrivate(true)
                                                       ->withPrivateGroup(true)
                                  );

        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * A "fixed" private-account preset whose serialized data is NULL (or fails to
     * deserialize) must be treated as if no preset applied at all: the block is
     * skipped rather than dereferencing a null hydrated preset, and the account is
     * updated exactly as it would be with no preset configured.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateWithPresetPrivateWithNullData()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto();
        $itemPreset = new ItemPreset([
                                         'id' => self::$faker->randomNumber(),
                                         'type' => self::$faker->colorName(),
                                         'userId' => self::$faker->randomNumber(),
                                         'userGroupId' => self::$faker->randomNumber(),
                                         'userProfileId' => self::$faker->randomNumber(),
                                         'fixed' => 1,
                                         'priority' => self::$faker->randomNumber(),
                                         'data' => null,
                                     ]);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()->buildUserData()->mutate(['isAdminApp' => true])
            )
        );

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountHistoryService->expects(self::once())->method('create');
        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn($itemPreset);
        $this->accountRepository->expects(self::exactly(2))->method('getById')
                                ->with($id)
                                ->willReturn(new QueryResult([$accountDataGenerator->buildAccount()]));
        $this->accountRepository->expects(self::once())->method('update')
            ->with($id, AccountModel::update($accountUpdateDto), true, true)
            ->willReturn(new QueryResult(null, 1));
        $this->accountItemsService->expects(self::once())->method('updateItems')
                                  ->with(true, $id, $accountUpdateDto);
        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * When an update payload omits the new owner or group (e.g. an edit form that only
     * touches unrelated fields), the account must keep its EXISTING owner/group instead of
     * being silently reassigned to null — a null owner/group would break the ACL checks
     * that key off those ids and could make the account inaccessible.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateDefaultsOmittedOwnerAndGroupToTheAccountsCurrentOnes()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto()
                                                  ->mutate(['userGroupId' => null, 'userId' => null]);
        $account = $accountDataGenerator->buildAccount();

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()->buildUserData()->mutate(['isAdminApp' => true])
            )
        );

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountHistoryService->expects(self::once())->method('create');
        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn(null);
        $this->accountRepository->expects(self::exactly(2))->method('getById')
                                ->with($id)
                                ->willReturn(new QueryResult([$account]));

        $expectedDto = $accountUpdateDto->mutate(
            ['userGroupId' => $account->getUserGroupId(), 'userId' => $account->getUserId()]
        );

        $this->accountRepository->expects(self::once())->method('update')
            ->with($id, AccountModel::update($expectedDto), true, true)
            ->willReturn(new QueryResult(null, 1));
        $this->accountItemsService->expects(self::once())->method('updateItems')
                                  ->with(true, $id, $expectedDto);
        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * If an update payload doesn't say who is making the edit (e.g. a caller that omits
     * userEditId), the account must record the CURRENT session user as the editor —
     * leaving it blank would break the "last edited by" audit trail every account edit
     * relies on.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateDefaultsOmittedUserEditIdToTheCurrentSessionUser()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto()->mutate(['userEditId' => null]);

        $userData = UserDto::fromModel(
            UserDataGenerator::factory()->buildUserData()->mutate(['isAdminApp' => true])
        );
        $this->context->setUserData($userData);

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountHistoryService->expects(self::once())->method('create');
        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn(null);
        $this->accountRepository->expects(self::exactly(2))->method('getById')
                                ->with($id)
                                ->willReturn(new QueryResult([$accountDataGenerator->buildAccount()]));

        $expectedDto = $accountUpdateDto->mutate(['userEditId' => $userData->id]);

        $this->accountRepository->expects(self::once())->method('update')
            ->with($id, AccountModel::update($expectedDto), true, true)
            ->willReturn(new QueryResult(null, 1));
        $this->accountItemsService->expects(self::once())->method('updateItems')
                                  ->with(true, $id, $expectedDto);
        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws SPException
     */
    public function testGetLinked()
    {
        $id = self::$faker->randomNumber();

        $this->accountRepository->expects(self::once())->method('getLinked')->with($id);

        $this->account->getLinked($id);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws SPException
     */
    public function testGetForUser()
    {
        $id = self::$faker->randomNumber();

        $this->accountRepository->expects(self::once())->method('getForUser')->with($id);

        $this->account->getForUser($id);
    }

    /**
     * @throws NoSuchItemException
     * @throws QueryException
     * @throws ConstraintException
     * @throws SPException
     */
    public function testGetPasswordForId()
    {
        $account = AccountPassItemWithIdAndName::buildFromSimpleModel(AccountDataGenerator::factory()->buildAccount());

        $this->accountRepository->expects(self::once())
                                ->method('getPasswordForId')
                                ->with($account->getId())
                                ->willReturn(new QueryResult([$account]));

        $this->assertEquals($account, $this->account->getPasswordForId($account->getId()));
    }

    /**
     * @throws NoSuchItemException
     * @throws QueryException
     * @throws ConstraintException
     * @throws SPException
     */
    public function testGetPasswordForIdNotFound()
    {
        $account = AccountDataGenerator::factory()->buildAccount();

        $this->accountRepository->expects(self::once())->method('getPasswordForId')
                                ->with($account->getId())->willReturn(new QueryResult([]));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Account not found');

        $this->account->getPasswordForId($account->getId());
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws ServiceException
     */
    public function testUpdatePasswordMasterPass()
    {
        $id = self::$faker->randomNumber();

        $encryptedPassword = new EncryptedPassword(self::$faker->password(), self::$faker->password());

        $result = new QueryResult(null, 1);

        $this->accountRepository->expects(self::once())->method('updatePassword')
                                ->with($id, $encryptedPassword)
            ->willReturn($result);

        $this->account->updatePasswordMasterPass($id, $encryptedPassword);
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws ServiceException
     */
    public function testUpdatePasswordMasterPassError()
    {
        $id = self::$faker->randomNumber();

        $encryptedPassword = new EncryptedPassword(self::$faker->password(), self::$faker->password());

        $this->accountRepository->expects(self::once())->method('updatePassword')
                                ->with($id, $encryptedPassword)
            ->willReturn(new QueryResult(null, 0));

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while updating the password');

        $this->account->updatePasswordMasterPass($id, $encryptedPassword);
    }

    /**
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function testGetById()
    {
        $id = self::$faker->randomNumber();
        $account = AccountDataGenerator::factory()->buildAccount();
        $result = new QueryResult([$account]);

        $this->accountRepository->expects(self::once())->method('getById')
                                ->with($id)->willReturn($result);

        $this->assertEquals($account, $this->account->getById($id));
    }

    /**
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function testGetByIdNotFound()
    {
        $id = self::$faker->randomNumber();
        $result = new QueryResult([]);

        $this->accountRepository->expects(self::once())->method('getById')
                                ->with($id)->willReturn($result);

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('The account doesn\'t exist');

        $this->account->getById($id);
    }

    /**
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function testGetByIdEnriched()
    {
        $id = self::$faker->randomNumber();
        $accountDataView = AccountDataGenerator::factory()->buildAccountDataView();
        $result = new QueryResult([$accountDataView]);

        $this->accountRepository->expects(self::once())->method('getByIdEnriched')
                                ->with($id)->willReturn($result);

        $this->assertEquals($accountDataView, $this->account->getByIdEnriched($id));
    }

    /**
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function testGetByIdEnrichedError()
    {
        $id = self::$faker->randomNumber();
        $result = new QueryResult([]);

        $this->accountRepository->expects(self::once())->method('getByIdEnriched')
                                ->with($id)->willReturn($result);

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('The account doesn\'t exist');

        $this->account->getByIdEnriched($id);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateBulk()
    {
        $accountDataGenerator = AccountDataGenerator::factory();
        $accounts = array_map(fn() => $accountDataGenerator->buildAccountUpdateDto(), range(0, 4));
        $accountsId = range(0, 4);
        $accountUpdateBulkDto = new AccountUpdateBulkDto($accountsId, $accounts);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'isAdminApp' => true,
                                         'isAdminAcc' => false
                                     ]
                                 )
            )
        );

        // Read once each: the same copy decides privacy, ownership and what goes into history.
        $consecutive = $accountsId;

        $this->accountRepository->expects(self::exactly(count($consecutive)))->method('getById')
                                ->with(...self::withConsecutive(...array_map(fn($v) => [$v], $consecutive)))
                                ->willReturn(new QueryResult([self::anAccountNobodyWithholds()]));
        $this->configService->expects(self::exactly(count($accountsId)))->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountItemsService->expects(self::exactly(count($accountsId)))
                                  ->method('updateItems')
                                  ->with(
                                      ...
                                      self::withConsecutive(
                                          ...
                                          array_map(fn($v) => [true, $v, $accounts[$v]], $accountsId)
                                      )
                                  );

        $this->account->updateBulk($accountUpdateBulkDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateBulkCannotChangePermissionsWithoutAdminApp()
    {
        $accountDataGenerator = AccountDataGenerator::factory();
        $accounts = array_map(fn() => $accountDataGenerator->buildAccountUpdateDto(), range(0, 4));
        $accountsId = range(0, 4);
        $accountUpdateBulkDto = new AccountUpdateBulkDto($accountsId, $accounts);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'isAdminApp' => false,
                                         'isAdminAcc' => false
                                     ]
                                 )
            )
        );

        $this->accountRepository->expects(self::exactly(count($accountsId)))->method('getById')
                                ->with(...self::withConsecutive(...array_map(fn($v) => [$v], $accountsId)))
                                ->willReturn(new QueryResult([self::anAccountNobodyWithholds()]));
        $this->configService->expects(self::exactly(count($accountsId)))->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountItemsService->expects(self::exactly(count($accountsId)))->method('updateItems')
                                  ->with(
                                      ...
                                      self::withConsecutive(
                                          ...
                                          array_map(fn($v) => [false, $v, $accounts[$v]], $accountsId)
                                      )
                                  );

        $this->account->updateBulk($accountUpdateBulkDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateBulkCanChangePermissionsWithAdminAcc()
    {
        $accountDataGenerator = AccountDataGenerator::factory();
        $accounts = array_map(fn() => $accountDataGenerator->buildAccountUpdateDto(), range(0, 4));
        $accountsId = range(0, 4);
        $accountUpdateBulkDto = new AccountUpdateBulkDto($accountsId, $accounts);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'isAdminApp' => true,
                                         'isAdminAcc' => false
                                     ]
                                 )
            )
        );

        $this->context->setUserProfile(new ProfileData(['accPermission' => false]));

        // Read once each: the same copy decides privacy, ownership and what goes into history.
        $consecutive = $accountsId;

        $this->accountRepository->expects(self::exactly(count($consecutive)))->method('getById')
                                ->with(...self::withConsecutive(...array_map(fn($v) => [$v], $consecutive)))
                                ->willReturn(new QueryResult([self::anAccountNobodyWithholds()]));
        $this->configService->expects(self::exactly(count($accountsId)))->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountItemsService->expects(self::exactly(count($accountsId)))->method('updateItems')
                                  ->with(
                                      ...
                                      self::withConsecutive(
                                          ...
                                          array_map(fn($v) => [true, $v, $accounts[$v]], $accountsId)
                                      )
                                  );

        $this->account->updateBulk($accountUpdateBulkDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateBulkCanChangePermissionsWithProfilePermission()
    {
        $accountDataGenerator = AccountDataGenerator::factory();
        $accounts = array_map(fn() => $accountDataGenerator->buildAccountUpdateDto(), range(0, 4));
        $accountsId = range(0, 4);
        $accountUpdateBulkDto = new AccountUpdateBulkDto($accountsId, $accounts);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'isAdminApp' => false,
                                         'isAdminAcc' => false
                                     ]
                                 )
            )
        );

        $this->context->setUserProfile(new ProfileData(['accPermission' => true]));

        // Read once each: the same copy decides privacy, ownership and what goes into history.
        $consecutive = $accountsId;

        $this->accountRepository->expects(self::exactly(count($consecutive)))->method('getById')
                                ->with(...self::withConsecutive(...array_map(fn($v) => [$v], $consecutive)))
                                ->willReturn(new QueryResult([self::anAccountNobodyWithholds()]));
        $this->configService->expects(self::exactly(count($accountsId)))->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());
        $this->accountItemsService->expects(self::exactly(count($accountsId)))->method('updateItems')
                                  ->with(
                                      ...self::withConsecutive(
                                      ...array_map(fn($v) => [true, $v, $accounts[$v]], $accountsId)
                                  )
                                  );

        $this->account->updateBulk($accountUpdateBulkDto);
    }

    /**
     * Same audit-trail guarantee as update(), but for the bulk-edit path: any account
     * whose dto omits userEditId in a bulk update must still be attributed to the user who
     * triggered the bulk action, rather than left without a recorded editor.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateBulkDefaultsOmittedUserEditIdToTheCurrentSessionUser()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountUpdateDto = $accountDataGenerator->buildAccountUpdateDto()->mutate(['userEditId' => null]);
        $accountUpdateBulkDto = new AccountUpdateBulkDto([$id], [$accountUpdateDto]);

        $userData = UserDto::fromModel(
            UserDataGenerator::factory()
                             ->buildUserData()
                             ->mutate(['isAdminApp' => false, 'isAdminAcc' => false])
        );
        $this->context->setUserData($userData);

        $this->accountRepository->expects(self::once())->method('getById')
                                ->with($id)
                                ->willReturn(new QueryResult([self::anAccountNobodyWithholds()]));
        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn(self::$faker->password());

        $expectedDto = $accountUpdateDto->mutate(['userEditId' => $userData->id]);

        $this->accountRepository->expects(self::once())->method('updateBulk')
            ->with($id, AccountModel::update($expectedDto), false, false);
        $this->accountItemsService->expects(self::once())->method('updateItems')
                                  ->with(false, $id, $expectedDto);

        $this->account->updateBulk($accountUpdateBulkDto);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testWithUsersById()
    {
        $accountDataGenerator = AccountDataGenerator::factory();
        $users = $accountDataGenerator->buildPermissionItems();
        $accountEnrichedDto = $accountDataGenerator->buildAccountEnrichedDto();

        $this->accountToUserRepository->expects(self::once())->method('getUsersByAccountId')
                                      ->with($accountEnrichedDto->getId())
                                      ->willReturn(new QueryResult($users));

        $out = $this->account->withUsers($accountEnrichedDto);

        $this->assertEquals($users, $out->getUsers());
    }

    /**
     * @throws ServiceException
     */
    public function testDelete()
    {
        $id = self::$faker->randomNumber();
        $password = self::$faker->password();
        $account = self::anAccountNobodyWithholds();
        $accountHistoryCreateDto = new AccountHistoryCreateDto($account, false, true, $password);

        $this->configService->expects(self::once())
                            ->method('getByParam')
                            ->with('masterPwd')
                            ->willReturn($password);

        $this->accountRepository->expects(self::once())
                                ->method('getById')
                                ->with($id)
                                ->willReturn(new QueryResult([$account]));
        $this->accountHistoryService->expects(self::once())->method('create')
                                    ->with($accountHistoryCreateDto);

        $this->accountRepository->expects(self::once())
                                ->method('delete')
                                ->with($id)
                                ->willReturn(new QueryResult(null, 1));

        $this->account->delete($id);
    }

    /**
     * The account manager deletes by the ids it is posted, and its grid leaves out an account
     * private to somebody else — so posting that id anyway must not delete it. Answered as not
     * found, as the grid answers by not listing it.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testDeleteRefusesAnAccountPrivateToSomebodyElse()
    {
        $id = self::$faker->randomNumber();
        $userData = $this->context->getUserData();
        $account = self::anAccountNobodyWithholds()->mutate(['isPrivate' => 1, 'userId' => $userData->id + 1]);

        $this->accountRepository->method('getById')->willReturn(new QueryResult([$account]));
        $this->accountHistoryService->expects(self::never())->method('create');
        $this->accountRepository->expects(self::never())->method('delete');

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('The account doesn\'t exist');

        $this->account->delete($id);
    }

    /**
     * Its owner still deletes it: privacy withholds an account from everybody else.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testTheOwnerMayDeleteTheirOwnPrivateAccount()
    {
        $id = self::$faker->randomNumber();
        $userData = $this->context->getUserData();
        $account = self::anAccountNobodyWithholds()->mutate(
            [
                'isPrivate' => 1,
                'isPrivateGroup' => 1,
                'userId' => $userData->id,
                'userGroupId' => $userData->userGroupId,
            ]
        );

        $this->configService->method('getByParam')->willReturn(self::$faker->password());
        $this->accountRepository->method('getById')->willReturn(new QueryResult([$account]));
        $this->accountHistoryService->expects(self::once())->method('create');
        $this->accountRepository->expects(self::once())->method('delete')->willReturn(new QueryResult(null, 1));

        $this->account->delete($id);
    }

    /**
     * A selection is refused whole when any account in it is private to somebody else's group —
     * nothing in it is deleted, and nothing goes into history.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testDeleteByIdBatchRefusesASelectionHoldingAnAccountPrivateToAnotherGroup()
    {
        $userData = $this->context->getUserData();
        $withheld = self::anAccountNobodyWithholds()->mutate(
            ['isPrivateGroup' => 1, 'userGroupId' => $userData->userGroupId + 1]
        );

        $this->accountRepository->method('getById')->willReturn(new QueryResult([$withheld]));
        $this->accountHistoryService->expects(self::never())->method('create');
        $this->accountRepository->expects(self::never())->method('deleteByIdBatch');

        $this->expectException(NoSuchItemException::class);

        $this->account->deleteByIdBatch([1, 2]);
    }

    /**
     * And a bulk edit does not overwrite one either.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateBulkRefusesAnAccountPrivateToSomebodyElse()
    {
        $userData = $this->context->getUserData();
        $withheld = self::anAccountNobodyWithholds()->mutate(['isPrivate' => 1, 'userId' => $userData->id + 1]);

        $this->accountRepository->method('getById')->willReturn(new QueryResult([$withheld]));
        $this->accountHistoryService->expects(self::never())->method('create');
        $this->accountRepository->expects(self::never())->method('updateBulk');

        $this->expectException(NoSuchItemException::class);

        $this->account->updateBulk(
            new AccountUpdateBulkDto([1], [1 => AccountDataGenerator::factory()->buildAccountUpdateDto()])
        );
    }

    /**
     * @throws ServiceException
     */
    public function testDeleteNotFound()
    {
        $id = self::$faker->randomNumber();
        $password = self::$faker->password();
        $account = self::anAccountNobodyWithholds();
        $accountHistoryCreateDto = new AccountHistoryCreateDto($account, false, true, $password);

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn($password);

        $this->accountRepository->expects(self::once())->method('getById')
                                ->with($id)->willReturn(new QueryResult([$account]));
        $this->accountHistoryService->expects(self::once())->method('create')
                                    ->with($accountHistoryCreateDto);


        $this->accountRepository->expects(self::once())->method('delete')
            ->with($id)
            ->willReturn(new QueryResult(null, 0));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Account not found');

        $this->account->delete($id);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testIncrementViewCounter()
    {
        $id = self::$faker->randomNumber();

        $this->accountRepository->expects(self::once())->method('incrementViewCounter')
            ->with($id)->willReturn(new QueryResult(null, 1));

        $this->assertTrue($this->account->incrementViewCounter($id));
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testIncrementViewCounterNoRows()
    {
        $id = self::$faker->randomNumber();

        $this->accountRepository->expects(self::once())->method('incrementViewCounter')
            ->with($id)
            ->willReturn(new QueryResult(null, 0));

        $this->assertFalse($this->account->incrementViewCounter($id));
    }

    public function testGetAllBasic()
    {
        $this->accountRepository->expects(self::once())->method('getAll');

        $this->account->getAllBasic();
    }

    /**
     * @throws NoSuchItemException
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testGetDataForLink()
    {
        $id = self::$faker->randomNumber();

        $queryResult = new QueryResult([new Simple()]);

        $this->accountRepository->expects(self::once())->method('getDataForLink')
                                ->with($id)->willReturn($queryResult);

        $this->account->getDataForLink($id);
    }

    /**
     * @throws NoSuchItemException
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testGetDataForLinkNotFound()
    {
        $id = self::$faker->randomNumber();

        $queryResult = new QueryResult();

        $this->accountRepository->expects(self::once())->method('getDataForLink')
                                ->with($id)->willReturn($queryResult);

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('The account doesn\'t exist');

        $this->account->getDataForLink($id);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    public function testRestoreRemoved()
    {
        $accountHistoryDto = AccountDataGenerator::factory()->buildAccountHistoryDto();

        $this->accountRepository->expects(self::once())->method('createRemoved')
                                ->with(
                                    AccountModel::restoreRemoved(
                                        $accountHistoryDto,
                                        $this->context->getUserData()->id
                                    )
                                )
                                ->willReturn(new QueryResult(null, 1));

        $this->account->restoreRemoved($accountHistoryDto);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    public function testRestoreRemovedError()
    {
        $accountHistoryDto = AccountDataGenerator::factory()->buildAccountHistoryDto();

        $queryResult = new QueryResult();

        $this->accountRepository->expects(self::once())->method('createRemoved')
                                ->with(
                                    AccountModel::restoreRemoved(
                                        $accountHistoryDto,
                                        $this->context->getUserData()->id
                                    )
                                )
                                ->willReturn($queryResult);

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error on restoring the account');

        $this->account->restoreRemoved($accountHistoryDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testEditPassword()
    {
        $id = self::$faker->randomNumber();
        $account = AccountDataGenerator::factory()->buildAccount();
        $accountUpdateDto = AccountUpdateDto::fromModel($account);

        $password = self::$faker->password();

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn($password);

        $this->accountRepository->expects(self::once())->method('getById')
                                ->with($id)->willReturn(new QueryResult([$account]));

        $accountHistoryCreateDto = new AccountHistoryCreateDto($account, true, false, $password);

        $this->accountHistoryService->expects(self::once())->method('create')
                                    ->with($accountHistoryCreateDto);

        $this->accountCryptService->expects(self::once())->method('getPasswordEncrypted')
            ->with($accountUpdateDto->pass)
                                  ->willReturn(
                                      new EncryptedPassword($accountUpdateDto->pass, $accountUpdateDto->key)
                                  );

        $this->accountRepository->expects(self::once())->method('editPassword')
            ->with($id, self::anAccountStampedNow(AccountModel::updatePassword($accountUpdateDto)))
            ->willReturn(new QueryResult(null, 1));

        $this->account->editPassword($id, $accountUpdateDto);
    }

    /**
     * The password-rotation path has its own audit-trail guarantee: a caller that rotates
     * a password without stating who did it must still have the current session user
     * recorded as the editor, exactly like a full account update would.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testEditPasswordDefaultsOmittedUserEditIdToTheCurrentSessionUser()
    {
        $id = self::$faker->randomNumber();
        $account = AccountDataGenerator::factory()->buildAccount();
        $accountUpdateDto = AccountUpdateDto::fromModel($account)->mutate(['userEditId' => null]);

        $password = self::$faker->password();

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn($password);

        $this->accountRepository->expects(self::once())->method('getById')
                                ->with($id)->willReturn(new QueryResult([$account]));

        $accountHistoryCreateDto = new AccountHistoryCreateDto($account, true, false, $password);

        $this->accountHistoryService->expects(self::once())->method('create')
                                    ->with($accountHistoryCreateDto);

        $userData = $this->context->getUserData();
        $expectedDto = $accountUpdateDto->mutate(['userEditId' => $userData->id]);

        $this->accountCryptService->expects(self::once())->method('getPasswordEncrypted')
            ->with($expectedDto->pass)
                                  ->willReturn(
                                      new EncryptedPassword($expectedDto->pass, $expectedDto->key)
                                  );

        $this->accountRepository->expects(self::once())->method('editPassword')
            ->with($id, self::anAccountStampedNow(AccountModel::updatePassword($expectedDto)))
            ->willReturn(new QueryResult(null, 1));

        $this->account->editPassword($id, $accountUpdateDto);
    }

    /**
     * @throws ServiceException
     */
    public function testRestoreModified()
    {
        $password = self::$faker->password();

        $this->configService->expects(self::once())
                            ->method('getByParam')
                            ->with('masterPwd')->willReturn($password);

        $accountDataGenerator = AccountDataGenerator::factory();
        $account = $accountDataGenerator->buildAccount()->mutate(['isPrivate' => 0, 'isPrivateGroup' => 0]);

        $accountHistoryDto = $accountDataGenerator->buildAccountHistoryDto();

        $this->accountRepository->expects(self::once())->method('getById')
            ->with($accountHistoryDto->accountId)->willReturn(new QueryResult([$account]));

        $accountHistoryCreateDto = new AccountHistoryCreateDto($account, true, false, $password);

        $this->accountHistoryService->expects(self::once())->method('create')
                                    ->with($accountHistoryCreateDto);

        // The privacy flags a restore may write are decided the way the edit screen decides them,
        // not taken from the snapshot — the harness user is an ordinary one, so both are refused.
        $restored = $accountHistoryDto->mutate(['isPrivate' => 0, 'isPrivateGroup' => 0]);

        $this->accountRepository->expects(self::once())->method('restoreModified')
                                ->with(
                                    $accountHistoryDto->accountId,
                                    AccountModel::restoreModified(
                                        $restored,
                                        $this->context->getUserData()->id
                                    )
                                )
                                ->willReturn(new QueryResult(null, 1));

        $this->account->restoreModified($accountHistoryDto);
    }

    /**
     * A restore cannot mark an account private for somebody who could not mark it private.
     *
     * `AccountForm::constrainPrivacyToPermission()` gates both flags on the edit screen — only an
     * application administrator, or the owner holding `isAccPrivate()` — and nothing re-applied it
     * on the way back from a history row. `SaveEditRestoreController` checks only
     * `ACCOUNT_EDIT_RESTORE`, which `AccountPermission` buckets with plain edit access, so anybody
     * the account was shared with for editing could restore an old version to hide it. `AccountAcl`
     * tests privacy *before* the administrator branch, so a private account disappears for account
     * administrators too.
     *
     * The same shape as the owner and group flags one field over, which this method already
     * refuses to take from the snapshot.
     *
     * @throws Exception
     */
    public function testRestoreModifiedCannotMakeAnAccountPrivate()
    {
        $this->configService->method('getByParam')->willReturn(self::$faker->password());

        $accountDataGenerator = AccountDataGenerator::factory();

        $this->accountRepository->method('getById')
             ->willReturn(new QueryResult([$accountDataGenerator->buildAccount()->mutate(['isPrivate' => 0, 'isPrivateGroup' => 0])]));

        $accountHistoryDto = $accountDataGenerator->buildAccountHistoryDto()
                                                  ->mutate(['isPrivate' => 1, 'isPrivateGroup' => 1]);

        $this->accountRepository
            ->expects(self::once())
            ->method('restoreModified')
            ->with(
                self::anything(),
                self::callback(
                    static fn(AccountModel $account): bool => (int)$account->getIsPrivate() === 0
                                                              && (int)$account->getIsPrivateGroup() === 0
                ),
                self::anything(),
                self::anything()
            )
            ->willReturn(new QueryResult(null, 1));

        $this->account->restoreModified($accountHistoryDto);
    }

    /**
     * @throws ServiceException
     */
    public function testRestoreModifiedError()
    {
        $password = self::$faker->password();

        $this->configService->expects(self::once())->method('getByParam')
                            ->with('masterPwd')->willReturn($password);

        $accountDataGenerator = AccountDataGenerator::factory();
        $account = $accountDataGenerator->buildAccount()->mutate(['isPrivate' => 0, 'isPrivateGroup' => 0]);

        $accountHistoryDto = $accountDataGenerator->buildAccountHistoryDto();

        $this->accountRepository->expects(self::once())->method('getById')
            ->with($accountHistoryDto->accountId)->willReturn(new QueryResult([$account]));

        $accountHistoryCreateDto = new AccountHistoryCreateDto($account, true, false, $password);

        $this->accountHistoryService->expects(self::once())->method('create')
                                    ->with($accountHistoryCreateDto);


        // As above: the privacy flags are decided rather than taken from the snapshot.
        $restored = $accountHistoryDto->mutate(['isPrivate' => 0, 'isPrivateGroup' => 0]);

        $this->accountRepository->expects(self::once())->method('restoreModified')
                                ->with(
                                    $accountHistoryDto->accountId,
                                    AccountModel::restoreModified(
                                        $restored,
                                        $this->context->getUserData()->id
                                    )
                                )
                                ->willReturn(new QueryResult(null, 0));

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error on restoring the account');

        $this->account->restoreModified($accountHistoryDto);
    }

    public function testSearch()
    {
        $itemSearch = ItemSearchDataGenerator::factory()->buildItemSearchData();

        $this->accountRepository->expects(self::once())->method('search')->with($itemSearch);

        $this->account->search($itemSearch);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testWithTagsById()
    {
        $accountDataGenerator = AccountDataGenerator::factory();
        $tags = $accountDataGenerator->buildItemData();
        $accountEnrichedDto = $accountDataGenerator->buildAccountEnrichedDto();

        $this->accountToTagRepository->expects(self::once())->method('getTagsByAccountId')
                                     ->with($accountEnrichedDto->getId())
                                     ->willReturn(new QueryResult($tags));

        $out = $this->account->withTags($accountEnrichedDto);

        $this->assertEquals($tags, $out->getTags());
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testCreate()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountCreateDto = $accountDataGenerator->buildAccountCreateDto();

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'isAdminApp' => true,
                                         'isAdminAcc' => false
                                     ]
                                 )
            )
        );

        $encryptedPassword = new EncryptedPassword(self::$faker->password(), self::$faker->password());

        $this->accountCryptService->expects(self::once())->method('getPasswordEncrypted')
            ->with($accountCreateDto->pass)
                                  ->willReturn($encryptedPassword);

        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn(null);

        $encryptedDto = $accountCreateDto->withEncryptedPassword($encryptedPassword);

        $this->accountRepository->expects(self::once())->method('create')
            ->with(self::anAccountStampedNow(AccountModel::create($encryptedDto)))
            ->willReturn(new QueryResult(null, 0, $id));

        $this->accountItemsService->expects(self::once())->method('addItems')
                                  ->with(true, $id, $encryptedDto);

        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->create($accountCreateDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testCreateCannotChangePermissions()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $userData = $this->context->getUserData();
        $accountCreateDto = $accountDataGenerator->buildAccountCreateDto()
            ->withUserId($userData->id)
            ->withUserGroupId($userData->userGroupId);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'id' => $userData->id,
                                         'userGroupId' => $userData->userGroupId,
                                         'isAdminApp' => false,
                                         'isAdminAcc' => false
                                     ]
                                 )
            )
        );

        $encryptedPassword = new EncryptedPassword(self::$faker->password(), self::$faker->password());

        $this->accountCryptService->expects(self::once())->method('getPasswordEncrypted')
            ->with($accountCreateDto->pass)
                                  ->willReturn($encryptedPassword);

        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn(null);

        // Not allowed to mark it private, so both flags are written off whatever was asked.
        $encryptedDto = $accountCreateDto->withEncryptedPassword($encryptedPassword)
                                         ->withPrivate(false)
                                         ->withPrivateGroup(false);

        $this->accountRepository->expects(self::once())->method('create')
            ->with(self::anAccountStampedNow(AccountModel::create($encryptedDto)))
            ->willReturn(new QueryResult(null, 0, $id));

        $this->accountItemsService->expects(self::once())->method('addItems')
                                  ->with(false, $id, $encryptedDto);

        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->create($accountCreateDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testCreateWithPrivateForUser()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountCreateDto = $accountDataGenerator->buildAccountCreateDto()->withPrivateGroup(true);
        $itemPreset = new ItemPreset([
                                         'id' => self::$faker->randomNumber(),
                                         'type' => self::$faker->colorName(),
                                         'userId' => self::$faker->randomNumber(),
                                         'userGroupId' => self::$faker->randomNumber(),
                                         'userProfileId' => self::$faker->randomNumber(),
                                         'fixed' => 1,
                                         'priority' => self::$faker->randomNumber(),
                                         'data' => serialize(new AccountPrivate(true, true)),
                                     ]);


        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'id' => $accountCreateDto->userId,
                                         'isAdminApp' => true,
                                         'isAdminAcc' => false
                                     ]
                                 )
            )
        );


        $encryptedPassword = new EncryptedPassword(self::$faker->password(), self::$faker->password());

        $this->accountCryptService->expects(self::once())->method('getPasswordEncrypted')
            ->with($accountCreateDto->pass)
                                  ->willReturn($encryptedPassword);

        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn($itemPreset);

        $this->accountRepository->expects(self::once())->method('create')
                                ->with(
                                    new Callback(function (AccountModel $account) {
                                        return $account->getIsPrivate() === 1 && $account->getIsPrivateGroup() === 1;
                                    }),
                                )
            ->willReturn(new QueryResult(null, 0, $id));

        $this->accountItemsService->expects(self::once())->method('addItems')
                                  ->with(
                                      true,
                                      $id,
                                      $accountCreateDto->withEncryptedPassword($encryptedPassword)
                                                       ->withPrivate(true)
                                                       ->withPrivateGroup(true)
                                  );

        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->create($accountCreateDto);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testCreateWithPrivateForGroup()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountCreateDto = $accountDataGenerator->buildAccountCreateDto()->withPrivate(true);
        $itemPreset = new ItemPreset([
                                         'id' => self::$faker->randomNumber(),
                                         'type' => self::$faker->colorName(),
                                         'userId' => self::$faker->randomNumber(),
                                         'userGroupId' => self::$faker->randomNumber(),
                                         'userProfileId' => self::$faker->randomNumber(),
                                         'fixed' => 1,
                                         'priority' => self::$faker->randomNumber(),
                                         'data' => serialize(new AccountPrivate(true, true)),
                                     ]);

        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'userGroupId' => $accountCreateDto->userGroupId,
                                         'isAdminApp' => true,
                                         'isAdminAcc' => false
                                     ]
                                 )
            )
        );

        $encryptedPassword = new EncryptedPassword(self::$faker->password(), self::$faker->password());

        $this->accountCryptService->expects(self::once())->method('getPasswordEncrypted')
            ->with($accountCreateDto->pass)
                                  ->willReturn($encryptedPassword);

        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn($itemPreset);

        $this->accountRepository->expects(self::once())->method('create')
                                ->with(
                                    new Callback(function (AccountModel $account) {
                                        return $account->getIsPrivate() === 1 && $account->getIsPrivateGroup() === 1;
                                    }),
                                )
            ->willReturn(new QueryResult(null, 0, $id));

        $this->accountItemsService->expects(self::once())->method('addItems')
                                  ->with(
                                      true,
                                      $id,
                                      $accountCreateDto->withEncryptedPassword($encryptedPassword)
                                                       ->withPrivate(true)
                                                       ->withPrivateGroup(true)
                                  );

        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->create($accountCreateDto);
    }

    /**
     * A create payload that omits the owner or group (e.g. an API caller that doesn't
     * specify them) must not end up with a null owner/group on the new account — it must
     * default to the user who is creating it, or the account would be created
     * inaccessible under the ACL checks that key off those ids.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testCreateDefaultsOmittedOwnerAndGroupToTheCreatingUser()
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $accountCreateDto = $accountDataGenerator->buildAccountCreateDto()
                                                  ->mutate(['userGroupId' => null, 'userId' => null]);

        $userData = UserDto::fromModel(
            UserDataGenerator::factory()
                             ->buildUserData()
                             ->mutate(['isAdminApp' => true, 'isAdminAcc' => false])
        );
        $this->context->setUserData($userData);

        $encryptedPassword = new EncryptedPassword(self::$faker->password(), self::$faker->password());

        $this->accountCryptService->expects(self::once())->method('getPasswordEncrypted')
            ->with($accountCreateDto->pass)
                                  ->willReturn($encryptedPassword);

        $this->itemPresetService->expects(self::once())->method('getForCurrentUser')
                                ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PRIVATE)
                                ->willReturn(null);

        $expectedDto = $accountCreateDto
            ->mutate(['userGroupId' => $userData->userGroupId, 'userId' => $userData->id])
            ->withEncryptedPassword($encryptedPassword);

        $this->accountRepository->expects(self::once())->method('create')
            ->with(self::anAccountStampedNow(AccountModel::create($expectedDto)))
            ->willReturn(new QueryResult(null, 0, $id));

        $this->accountItemsService->expects(self::once())->method('addItems')
                                  ->with(true, $id, $expectedDto);

        $this->accountPresetService->expects(self::once())->method('addPresetPermissions')->with($id);

        $this->account->create($accountCreateDto);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testGetTotalNumAccounts()
    {
        $num = self::$faker->randomNumber();

        $this->accountRepository->expects(self::once())->method('getTotalNumAccounts')
            ->willReturn(new QueryResult([new Simple(['num' => $num])]));

        $this->assertEquals($num, $this->account->getTotalNumAccounts());
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function testGetPasswordHistoryForId()
    {
        $account = AccountPassItemWithIdAndName::buildFromSimpleModel(AccountDataGenerator::factory()->buildAccount());

        $this->accountRepository->expects(self::once())
                                ->method('getPasswordHistoryForId')
                                ->with($account->getId())
                                ->willReturn(new QueryResult([$account]));

        $this->account->getPasswordHistoryForId($account->getId());
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws NoSuchItemException
     * @throws SPException
     */
    public function testGetPasswordHistoryForIdNotFound()
    {
        $id = self::$faker->randomNumber();

        $this->accountRepository->expects(self::once())->method('getPasswordHistoryForId')
                                ->with($id)->willReturn(new QueryResult([]));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('The account doesn\'t exist');

        $this->account->getPasswordHistoryForId($id);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testGetAccountsPassData()
    {
        $this->accountRepository->expects(self::once())->method('getAccountsPassData')
                                ->willReturn(new QueryResult([new AccountModel()]));

        $this->account->getAccountsPassData();
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testDeleteByIdBatch()
    {
        $ids = array_map(fn() => self::$faker->randomNumber(), range(0, 4));

        // Each account goes into history before it is removed, exactly as deleting one at a time
        // does — that entry is what restoreRemoved() rebuilds a deleted account from.
        $this->givenEachAccountIsPushedIntoHistory(count($ids));

        $this->accountRepository->expects(self::once())->method('deleteByIdBatch')
            ->with($ids)->willReturn(new QueryResult(null, count($ids)));

        $this->account->deleteByIdBatch($ids);
    }

    /**
     * A selection of five where only four were still there to delete is not five deleted. It used
     * to refuse only when nothing at all was affected, unlike every other batch delete.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testDeleteByIdBatchRefusesWhenFewerAccountsWereDeleted()
    {
        $ids = array_map(fn() => self::$faker->randomNumber(), range(0, 4));

        $this->givenEachAccountIsPushedIntoHistory(count($ids));

        $this->accountRepository->expects(self::once())->method('deleteByIdBatch')
            ->with($ids)->willReturn(new QueryResult(null, count($ids) - 1));

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while deleting the accounts');

        $this->account->deleteByIdBatch($ids);
    }

    /**
     * @param int $count how many accounts the batch covers
     * @throws Exception
     */
    private function givenEachAccountIsPushedIntoHistory(int $count): void
    {
        $this->configService->method('getByParam')->willReturn(self::$faker->password());

        $this->accountRepository
            ->method('getById')
            ->willReturn(new QueryResult([self::anAccountNobodyWithholds()]));

        $this->accountHistoryService->expects(self::exactly($count))->method('create');
    }
    /**
     * An account private to nobody, so the manager's paths — which refuse one private to somebody
     * else — act on it. The generator draws both flags at random for a random owner.
     */
    private static function anAccountNobodyWithholds(): AccountModel
    {
        return AccountDataGenerator::factory()->buildAccount()->mutate(['isPrivate' => 0, 'isPrivateGroup' => 0]);
    }


    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testDeleteByIdBatchError()
    {
        $ids = array_map(fn() => self::$faker->randomNumber(), range(0, 4));

        $this->givenEachAccountIsPushedIntoHistory(count($ids));

        $this->accountRepository->expects(self::once())->method('deleteByIdBatch')
            ->with($ids)->willReturn(new QueryResult(null, 0));

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while deleting the accounts');

        $this->account->deleteByIdBatch($ids);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testWithUserGroupsById()
    {
        $accountDataGenerator = AccountDataGenerator::factory();
        $userGroups = $accountDataGenerator->buildPermissionItems();
        $accountEnrichedDto = $accountDataGenerator->buildAccountEnrichedDto();

        $this->accountToUserGroupRepository->expects(self::once())->method('getUserGroupsByAccountId')
                                           ->with($accountEnrichedDto->getId())
                                           ->willReturn(new QueryResult($userGroups));

        $out = $this->account->withUserGroups($accountEnrichedDto);

        $this->assertEquals($userGroups, $out->getUserGroups());
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testIncrementDecryptCounter()
    {
        $id = self::$faker->randomNumber();

        $this->accountRepository->expects(self::once())->method('incrementDecryptCounter')
            ->with($id)
            ->willReturn(new QueryResult(null, 1));

        $this->assertTrue($this->account->incrementDecryptCounter($id));
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testIncrementDecryptCounterNoRows()
    {
        $id = self::$faker->randomNumber();

        $this->accountRepository->expects(self::once())->method('incrementDecryptCounter')
            ->with($id)
            ->willReturn(new QueryResult(null, 0));

        $this->assertFalse($this->account->incrementDecryptCounter($id));
    }

    /**
     * An edit whose WHERE matched no row has saved nothing, and must not come back as saved.
     *
     * `restoreModified()`, `updatePasswordMasterPass()`, `delete()` and `deleteByIdBatch()` all
     * check what they affected; `update()` and `editPassword()` were the two writes in this service
     * that threw the count away, so editing an account another session had just deleted answered
     * with success. `addHistory()` reads the account first and catches the ordinary case, which is
     * why this needs the repository to report the miss directly.
     *
     * @throws Exception
     */
    public function testUpdateThatMatchedNoRowIsNotReportedAsSaved(): void
    {
        $id = self::$faker->numberBetween(1, 1000);
        $accountUpdateDto = AccountDataGenerator::factory()->buildAccountUpdateDto();

        $this->accountRepository
            ->method('getById')
            ->willReturn(new QueryResult([AccountDataGenerator::factory()->buildAccount()]));

        // addHistory() writes the row it is about to replace, and needs the master-pass hash.
        $this->configService->method('getByParam')->willReturn(self::$faker->sha1());

        $this->accountRepository
            ->expects(self::once())
            ->method('update')
            ->willReturn(new QueryResult(null, 0));

        // Nothing downstream of the write may run for an account that is not there.
        $this->accountItemsService->expects(self::never())->method('updateItems');
        $this->accountPresetService->expects(self::never())->method('addPresetPermissions');

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Account not found');

        $this->account->update($id, $accountUpdateDto);
    }

    /**
     * The same for a password change, which is the other write that discarded the count.
     *
     * @throws Exception
     */
    public function testEditPasswordThatMatchedNoRowIsNotReportedAsSaved(): void
    {
        $id = self::$faker->numberBetween(1, 1000);
        $accountUpdateDto = AccountDataGenerator::factory()->buildAccountUpdateDto();

        $this->accountRepository
            ->method('getById')
            ->willReturn(new QueryResult([AccountDataGenerator::factory()->buildAccount()]));

        // addHistory() writes the row it is about to replace, and needs the master-pass hash.
        $this->configService->method('getByParam')->willReturn(self::$faker->sha1());

        $this->accountCryptService
            ->method('getPasswordEncrypted')
            ->willReturn(new EncryptedPassword(self::$faker->password(), self::$faker->password()));

        $this->accountRepository
            ->expects(self::once())
            ->method('editPassword')
            ->willReturn(new QueryResult(null, 0));

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('Account not found');

        $this->account->editPassword($id, $accountUpdateDto);
    }

    /**
     * An account whose sharing could not be applied is not saved at all.
     *
     * `addItems()` used to catch and log, so a create whose group/user/tag insert failed part-way
     * left the account stored with whatever subset had landed first — or with nothing shared, if
     * the first call threw — and answered with plain success. Those three tables each carry a
     * foreign key to the row they name, so a group, user or tag deleted between the form being
     * drawn and submitted reaches exactly that.
     *
     * The account create already runs inside `transactionAware()`; what was missing was letting the
     * failure reach it. Asserted through the service rather than on `addItems()` directly, because
     * the thing that matters is that the *account* goes with it.
     *
     * @throws Exception
     */
    public function testCreateIsAbandonedWhenItsSharingCannotBeApplied()
    {
        $accountCreateDto = AccountDataGenerator::factory()->buildAccountCreateDto();

        $this->accountCryptService
            ->method('getPasswordEncrypted')
            ->willReturn(new EncryptedPassword(self::$faker->password(), self::$faker->password()));

        $this->itemPresetService->method('getForCurrentUser')->willReturn(null);

        $this->accountRepository
            ->method('create')
            ->willReturn(new QueryResult(null, 0, self::$faker->numberBetween(1, 1000)));

        $this->accountItemsService
            ->expects(self::once())
            ->method('addItems')
            ->willThrowException(SPException::error('a shared group no longer exists'));

        // Nothing after the sharing runs, and the transaction the create sits in takes the account
        // with it.
        $this->accountPresetService->expects(self::never())->method('addPresetPermissions');

        $this->expectException(SPException::class);
        $this->expectExceptionMessage('a shared group no longer exists');

        $this->account->create($accountCreateDto);
    }

    /**
     * The account the service is expected to write, give or take the second it was stamped in.
     *
     * `AccountUseCases::create()` and `::updatePassword()` stamp `passDate` with `time()`, and a
     * test that builds its expectation by calling the same factory calls `time()` a moment before
     * the production code does. Whenever the second ticks between the two the models differ by one
     * and the test fails — a real failure on CI, roughly once in a few hundred runs, in whichever
     * pull request happened to be open. It is not the code being wrong, and it is not reproducible
     * on demand, which is what made it read as a mystery.
     *
     * Everything else is still compared exactly: only `passDate` is taken from the actual model,
     * and only after it has been checked for being a timestamp from the last few seconds — so a
     * factory that stopped stamping it, or stamped something else, still fails.
     */
    private static function anAccountStampedNow(AccountModel $expected): Callback
    {
        return self::callback(static function (AccountModel $actual) use ($expected): bool {
            $now = time();

            self::assertGreaterThanOrEqual($now - 10, $actual->getPassDate());
            self::assertLessThanOrEqual($now, $actual->getPassDate());

            self::assertEquals($expected->mutate(['passDate' => $actual->getPassDate()]), $actual);

            return true;
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        $accountRepositoryMethods = array_filter(
            get_class_methods(AccountRepositoryStub::class),
            static fn(string $method) => $method != 'transactionAware'
        );

        $this->accountRepository = $this->createPartialMock(AccountRepositoryStub::class, $accountRepositoryMethods);
        $this->accountToUserGroupRepository = $this->createMock(AccountToUserGroupRepository::class);
        $this->accountToUserRepository = $this->createMock(AccountToUserRepository::class);
        $this->accountToTagRepository = $this->createMock(AccountToTagRepository::class);
        $this->itemPresetService = $this->createMock(ItemPresetService::class);
        $this->accountHistoryService = $this->createMock(AccountHistoryService::class);
        $this->configService = $this->createMock(ConfigService::class);
        $this->accountCryptService = $this->createMock(AccountCryptService::class);
        $this->accountItemsService = $this->createMock(AccountItemsService::class);
        $this->accountPresetService = $this->createMock(AccountPresetService::class);

        $this->publicLinkRepository = $this->createMock(PublicLinkRepository::class);

        $this->account = new Account(
            $this->application,
            $this->accountRepository,
            $this->accountToUserGroupRepository,
            $this->accountToUserRepository,
            $this->accountToTagRepository,
            $this->itemPresetService,
            $this->accountHistoryService,
            $this->accountItemsService,
            $this->accountPresetService,
            $this->configService,
            $this->accountCryptService,
            $this->publicLinkRepository
        );
    }

    /**
     * The edit form does not carry the password expiry, so an edit must leave the stored one.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateKeepsThePasswordExpiryItWasNotGiven(): void
    {
        $id = self::$faker->randomNumber();
        $expiry = time() + 86400;
        $accountDataGenerator = AccountDataGenerator::factory();
        $stored = $accountDataGenerator->buildAccount()->mutate(['passDateChange' => $expiry]);

        $this->configService->method('getByParam')->willReturn(self::$faker->password());
        $this->itemPresetService->method('getForCurrentUser')->willReturn(null);
        $this->accountRepository->method('getById')->willReturn(new QueryResult([$stored]));
        $this->accountRepository->expects(self::once())->method('update')
            ->with(
                $id,
                self::callback(static fn(AccountModel $account) => $account->getPassDateChange() === $expiry)
            )
            ->willReturn(new QueryResult(null, 1));

        $this->account->update(
            $id,
            $accountDataGenerator->buildAccountUpdateDto()->mutate(['passDateChange' => null])
        );
    }

    /**
     * Restoring an old version writes to the account, so it is refused like an edit when the
     * account is private to somebody else.
     */
    public function testRestoreModifiedRefusesAnAccountPrivateToSomebodyElse(): void
    {
        $accountDataGenerator = AccountDataGenerator::factory();

        $this->accountRepository->method('getById')->willReturn(
            new QueryResult([
                $accountDataGenerator->buildAccount()->mutate(
                    ['isPrivate' => 1, 'userId' => $this->context->getUserData()->id + 1]
                ),
            ])
        );
        $this->accountRepository->expects(self::never())->method('restoreModified');

        $this->expectException(NoSuchItemException::class);

        $this->account->restoreModified($accountDataGenerator->buildAccountHistoryDto());
    }

    /**
     * Somebody who may not mark accounts private may not undo it either.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testUpdateKeepsThePrivacyTheCallerMayNotChange(): void
    {
        $id = self::$faker->randomNumber();
        $accountDataGenerator = AccountDataGenerator::factory();
        $userData = UserDto::fromModel(
            UserDataGenerator::factory()->buildUserData()->mutate(['isAdminApp' => false, 'isAdminAcc' => false])
        );

        $this->context->setUserData($userData);
        $this->context->setUserProfile(new ProfileData(['accPrivate' => false, 'accPrivateGroup' => false]));

        $stored = $accountDataGenerator->buildAccount()->mutate(
            [
                'userId' => $userData->id,
                'userGroupId' => $userData->userGroupId,
                'isPrivate' => 1,
                'isPrivateGroup' => 1,
            ]
        );

        $this->configService->method('getByParam')->willReturn(self::$faker->password());
        $this->itemPresetService->method('getForCurrentUser')->willReturn(null);
        $this->accountRepository->method('getById')->willReturn(new QueryResult([$stored]));
        $this->accountRepository->expects(self::once())->method('update')
            ->with(
                $id,
                self::callback(
                    static fn(AccountModel $account) => $account->getIsPrivate() === 1
                                                         && $account->getIsPrivateGroup() === 1
                )
            )
            ->willReturn(new QueryResult(null, 1));

        $this->account->update(
            $id,
            $accountDataGenerator->buildAccountUpdateDto()->withPrivate(false)->withPrivateGroup(false)
        );
    }

    /**
     * A link stayed when its account was deleted. It was listed nowhere, and the user who had made it
     * could not be deleted because of it.
     *
     * @throws ServiceException
     * @throws SPException
     */
    public function testTheLinksOfTheDeletedAccountsGoWithThem(): void
    {
        $this->configService->method('getByParam')->willReturn('a-hash');
        $this->accountRepository->method('getById')->willReturnCallback(
            static fn() => new QueryResult([
                AccountDataGenerator::factory()->buildAccount()->mutate(['isPrivate' => 0, 'isPrivateGroup' => 0])
            ])
        );
        $this->accountRepository->method('delete')->willReturn(new QueryResult(null, 1));
        $this->accountRepository->method('deleteByIdBatch')->willReturn(new QueryResult(null, 2));

        $deleted = [];
        $this->publicLinkRepository
            ->expects(self::exactly(2))
            ->method('deleteByAccountIds')
            ->willReturnCallback(static function (array $ids) use (&$deleted): void {
                $deleted[] = $ids;
            });

        $this->account->delete(1);
        $this->account->deleteByIdBatch([2, 3]);

        self::assertSame([[1], [2, 3]], $deleted);
    }

    /**
     * The form sends no expiry while expiration is turned off, and the stored one was erased: once it
     * was turned on again, that password never expired. One that is already past is not kept.
     *
     * @throws ServiceException
     * @throws SPException
     */
    #[TestWith([3600, true])]
    #[TestWith([-3600, false])]
    public function testEditPasswordKeepsTheExpiryThatWasNotSent(int $dueIn, bool $isKept): void
    {
        $passDateChange = time() + $dueIn;
        $account = AccountDataGenerator::factory()->buildAccount()->mutate(['passDateChange' => $passDateChange]);
        $accountUpdateDto = AccountUpdateDto::fromModel($account)->mutate(['passDateChange' => null]);

        $this->configService->method('getByParam')->willReturn('a-hash');
        $this->accountRepository->method('getById')->willReturn(new QueryResult([$account]));
        $this->accountCryptService->method('getPasswordEncrypted')->willReturn(new EncryptedPassword('a', 'b'));

        $this->accountRepository
            ->expects(self::once())
            ->method('editPassword')
            ->with(1, self::callback(
                static fn(AccountModel $saved) => $saved->getPassDateChange() === ($isKept ? $passDateChange : null)
            ))
            ->willReturn(new QueryResult(null, 1));

        $this->account->editPassword(1, $accountUpdateDto);
    }

    /**
     * The form asks for no password when the account is linked to another, and sends none. Creating
     * it failed.
     *
     * @throws ServiceException
     */
    public function testCreateALinkedAccountWithoutAPassword(): void
    {
        $accountCreateDto = AccountCreateDto::fromArray(
            ['name' => 'linked', 'clientId' => 1, 'categoryId' => 1, 'parentId' => 5]
        );

        $this->accountCryptService->expects(self::once())->method('getPasswordEncrypted')
                                  ->with('')
                                  ->willReturn(new EncryptedPassword('pass', 'key'));
        $this->accountRepository->expects(self::once())->method('create')->willReturn(new QueryResult(null, 0, 7));

        self::assertSame(7, $this->account->create($accountCreateDto));
    }
}
