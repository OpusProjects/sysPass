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

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Account\Ports\AccountToUserGroupRepository;
use SP\Domain\Account\Ports\AccountToUserRepository;
use SP\Application\Account\Services\AccountPreset;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\NoSuchPropertyException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\Exceptions\ValidationException;
use SP\Domain\ItemPreset\Models\ItemPreset;
use SP\Domain\ItemPreset\Models\Password;
use SP\Domain\ItemPreset\Ports\ItemPresetInterface;
use SP\Application\ItemPreset\Ports\ItemPresetService;
use SP\Domain\Common\Validators\PasswordValidator;
use SP\Domain\Common\Validators\ValidatorInterface;
use SP\Tests\Support\Generators\AccountDataGenerator;
use SP\Tests\Support\Generators\ItemPresetDataGenerator;
use SP\Domain\User\Ports\UserRepository;
use SP\Domain\User\Ports\UserGroupRepository;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Domain\ItemPreset\Models\AccountPermission;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class AccountPresetServiceTest
 *
 */
#[Group('unitary')]
#[AllowMockObjectsWithoutExpectations]
class AccountPresetTest extends UnitaryTestCase
{

    private ItemPresetService|MockObject            $itemPresetService;
    private AccountPreset                           $accountPreset;
    private ValidatorInterface|MockObject           $passwordValidator;
    private MockObject|AccountToUserGroupRepository $accountToUserGroupRepository;
    private AccountToUserRepository|MockObject      $accountToUserRepository;
    private UserRepository|MockObject               $userRepository;
    private UserGroupRepository|MockObject          $userGroupRepository;
    /** @var int[] Ids a test has decided are gone from the database. */
    private array                                   $deletedIds = [];

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws ValidationException
     * @throws NoSuchPropertyException
     * @throws SPException
     */
    public function testCheckPasswordPreset(): void
    {
        $this->config->getConfigData()->setAccountExpireEnabled(true);

        $itemPresetDataGenerator = ItemPresetDataGenerator::factory();
        $itemPreset = $itemPresetDataGenerator->buildItemPresetData($itemPresetDataGenerator->buildPassword())
                                              ->mutate(['fixed' => 1]);

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD)
            ->willReturn($itemPreset);
        $this->passwordValidator
            ->expects(self::once())
            ->method('validate')
            ->with(self::callback(static fn($password) => $password instanceof Password));

        $this->accountPreset->checkPasswordPreset(AccountDataGenerator::factory()->buildAccountCreateDto());
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCheckPasswordPresetThrowsValidatorException(): void
    {
        $this->config->getConfigData()->setAccountExpireEnabled(true);

        $itemPresetDataGenerator = ItemPresetDataGenerator::factory();
        $itemPreset = $itemPresetDataGenerator->buildItemPresetData($itemPresetDataGenerator->buildPassword())
                                              ->mutate(['fixed' => 1]);

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD)
            ->willReturn($itemPreset);
        $this->passwordValidator
            ->expects(self::once())
            ->method('validate')
            ->with(self::callback(static fn($password) => $password instanceof Password))
            ->willThrowException(new ValidationException('test'));

        $this->expectException(ValidationException::class);

        $this->accountPreset->checkPasswordPreset(AccountDataGenerator::factory()->buildAccountCreateDto());
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCheckPasswordPresetWithoutFixed(): void
    {
        $itemPresetDataGenerator = ItemPresetDataGenerator::factory();
        $itemPreset = $itemPresetDataGenerator->buildItemPresetData($itemPresetDataGenerator->buildPassword())
                                              ->mutate(['fixed' => 0]);

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD)
            ->willReturn($itemPreset);
        $this->passwordValidator
            ->expects(self::never())
            ->method('validate');

        $this->accountPreset->checkPasswordPreset(AccountDataGenerator::factory()->buildAccountCreateDto());
    }

    /**
     * A "fixed" preset's expiry acts as a CEILING on the rotation deadline: an
     * account with no deadline set yet (null or 0) must have one set to the
     * policy's limit (now + preset expire time).
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    #[TestWith([null])]
    #[TestWith([0])]
    public function testCheckPasswordPresetWithUnsetPassDateChangeIsSetToPolicyLimit(?int $passDateChange): void
    {
        $expireDays = self::$faker->numberBetween(1, 30);
        $expireTimePreset = $expireDays * Password::EXPIRE_TIME_MULTIPLIER;

        $itemPresetDataGenerator = ItemPresetDataGenerator::factory();
        $passwordPreset = $this->buildPasswordPresetWithExpireDays($expireDays);
        $itemPreset = $itemPresetDataGenerator->buildItemPresetData($passwordPreset)->mutate(['fixed' => 1]);

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD)
            ->willReturn($itemPreset);
        $this->passwordValidator
            ->expects(self::once())
            ->method('validate');

        $accountDto = AccountDataGenerator::factory()->buildAccountCreateDto()
                                           ->mutate(['passDateChange' => $passDateChange]);

        $before = time();
        $out = $this->accountPreset->checkPasswordPreset($accountDto);
        $after = time();

        self::assertGreaterThanOrEqual($before + $expireTimePreset, $out->passDateChange);
        self::assertLessThanOrEqual($after + $expireTimePreset, $out->passDateChange);
    }

    /**
     * A "fixed" preset's expiry acts as a CEILING: a deadline set later than the
     * policy's limit (now + preset expire time) must be clamped DOWN to that limit.
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCheckPasswordPresetWithLaterPassDateChangeIsClampedToPolicyLimit(): void
    {
        $expireDays = self::$faker->numberBetween(1, 30);
        $expireTimePreset = $expireDays * Password::EXPIRE_TIME_MULTIPLIER;

        $itemPresetDataGenerator = ItemPresetDataGenerator::factory();
        $passwordPreset = $this->buildPasswordPresetWithExpireDays($expireDays);
        $itemPreset = $itemPresetDataGenerator->buildItemPresetData($passwordPreset)->mutate(['fixed' => 1]);

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD)
            ->willReturn($itemPreset);
        $this->passwordValidator
            ->expects(self::once())
            ->method('validate');

        // A user-chosen deadline further away than the policy allows (e.g. the
        // policy mandates rotation every 90 days, but this account is set to
        // rotate in a year).
        $accountDto = AccountDataGenerator::factory()->buildAccountCreateDto()
                                           ->mutate(['passDateChange' => time() + $expireTimePreset + 31536000]);

        $before = time();
        $out = $this->accountPreset->checkPasswordPreset($accountDto);
        $after = time();

        self::assertGreaterThanOrEqual($before + $expireTimePreset, $out->passDateChange);
        self::assertLessThanOrEqual($after + $expireTimePreset, $out->passDateChange);
    }

    /**
     * The lifetime cap survives an edit, and asks nothing about the password.
     *
     * The clamp used to live only in `checkPasswordPreset()`, which is called where a password is
     * being set — creating an account, copying one, changing its password. Editing an account
     * writes `passDateChange` just the same, from a field the form offers, and none of those paths
     * clamped it: an account created under a ninety-day policy could be edited a moment later to
     * expire in a decade, and bulk edit could do it to a selection at once.
     *
     * The password validator must not run here. An edit carries no password, and
     * `PasswordValidator::validate()` measures `mb_strlen('')` against the required length and
     * throws — so validating would refuse every edit while a fixed preset existed. `expects(never())`
     * is the point of this test as much as the clamp is.
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCheckPasswordExpiryClampsAnEditWithoutValidatingThePassword(): void
    {
        $expireDays = self::$faker->numberBetween(1, 30);
        $expireTimePreset = $expireDays * Password::EXPIRE_TIME_MULTIPLIER;

        $itemPreset = ItemPresetDataGenerator::factory()
            ->buildItemPresetData($this->buildPasswordPresetWithExpireDays($expireDays))
            ->mutate(['fixed' => 1]);

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD)
            ->willReturn($itemPreset);

        $this->passwordValidator
            ->expects(self::never())
            ->method('validate');

        // An edit: no password, and a deadline further out than the policy allows.
        $accountDto = AccountDataGenerator::factory()->buildAccountUpdateDto()
                                          ->mutate([
                                              'pass' => '',
                                              'passDateChange' => time() + $expireTimePreset + 31536000,
                                          ]);

        $before = time();
        $out = $this->accountPreset->checkPasswordExpiry($accountDto);
        $after = time();

        self::assertGreaterThanOrEqual($before + $expireTimePreset, $out->passDateChange);
        self::assertLessThanOrEqual($after + $expireTimePreset, $out->passDateChange);
    }

    /**
     * A deadline already stricter than the policy is left alone by the edit path too.
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCheckPasswordExpiryLeavesAStricterDeadlineAlone(): void
    {
        $expireDays = self::$faker->numberBetween(10, 30);

        $itemPreset = ItemPresetDataGenerator::factory()
            ->buildItemPresetData($this->buildPasswordPresetWithExpireDays($expireDays))
            ->mutate(['fixed' => 1]);

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->willReturn($itemPreset);

        $stricter = time() + 60;

        $out = $this->accountPreset->checkPasswordExpiry(
            AccountDataGenerator::factory()->buildAccountUpdateDto()->mutate(['passDateChange' => $stricter])
        );

        self::assertSame($stricter, $out->passDateChange, 'the cap is a ceiling, not a floor');
    }

    /**
     * A preset that is not fixed is a suggestion, and an edit is left as it was.
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCheckPasswordExpiryIgnoresAPresetThatIsNotFixed(): void
    {
        $itemPreset = ItemPresetDataGenerator::factory()
            ->buildItemPresetData($this->buildPasswordPresetWithExpireDays(1))
            ->mutate(['fixed' => 0]);

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->willReturn($itemPreset);

        $wanted = time() + 31536000;

        $out = $this->accountPreset->checkPasswordExpiry(
            AccountDataGenerator::factory()->buildAccountUpdateDto()->mutate(['passDateChange' => $wanted])
        );

        self::assertSame($wanted, $out->passDateChange);
    }

    /**
     * A "fixed" preset's expiry acts as a CEILING, not a floor: a deadline that is
     * already earlier (stricter) than the policy's limit must be left untouched.
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCheckPasswordPresetWithEarlierPassDateChangeIsUnchanged(): void
    {
        $expireDays = self::$faker->numberBetween(10, 30);
        $expireTimePreset = $expireDays * Password::EXPIRE_TIME_MULTIPLIER;

        $itemPresetDataGenerator = ItemPresetDataGenerator::factory();
        $passwordPreset = $this->buildPasswordPresetWithExpireDays($expireDays);
        $itemPreset = $itemPresetDataGenerator->buildItemPresetData($passwordPreset)->mutate(['fixed' => 1]);

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD)
            ->willReturn($itemPreset);
        $this->passwordValidator
            ->expects(self::once())
            ->method('validate');

        // A user-chosen deadline stricter than the policy requires (e.g. the
        // policy allows up to 30 days, but this account rotates in a week).
        $passDateChange = time() + Password::EXPIRE_TIME_MULTIPLIER * 7;
        $accountDto = AccountDataGenerator::factory()->buildAccountCreateDto()
                                           ->mutate(['passDateChange' => $passDateChange]);

        $out = $this->accountPreset->checkPasswordPreset($accountDto);

        self::assertSame($accountDto, $out);
        self::assertSame($passDateChange, $out->passDateChange);
    }

    /**
     * A "fixed" preset whose serialized data is NULL (or fails to deserialize) must be
     * treated as if no preset applied at all: the block is skipped and the validator is
     * never invoked, rather than dereferencing a null hydrated preset.
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCheckPasswordPresetWithNullData(): void
    {
        $this->config->getConfigData()->setAccountExpireEnabled(true);

        $itemPreset = new ItemPreset([
                                          'id' => self::$faker->randomNumber(3),
                                          'type' => self::$faker->colorName(),
                                          'userId' => self::$faker->randomNumber(3),
                                          'userGroupId' => self::$faker->randomNumber(3),
                                          'userProfileId' => self::$faker->randomNumber(3),
                                          'fixed' => 1,
                                          'priority' => self::$faker->randomNumber(3),
                                          'data' => null,
                                      ]);

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->with(ItemPresetInterface::ITEM_TYPE_ACCOUNT_PASSWORD)
            ->willReturn($itemPreset);
        $this->passwordValidator
            ->expects(self::never())
            ->method('validate');

        $accountDto = AccountDataGenerator::factory()->buildAccountCreateDto();

        $out = $this->accountPreset->checkPasswordPreset($accountDto);

        self::assertSame($accountDto, $out);
    }

    /**
     * @throws ConstraintException
     * @throws SPException
     * @throws QueryException
     */
    #[TestWith([0])]
    #[TestWith([1])]
    public function testAddPresetPermissions(int $fixed)
    {
        $itemPresetDataGenerator = ItemPresetDataGenerator::factory();
        $accountPermission = $itemPresetDataGenerator->buildAccountPermission();

        $itemPreset = $itemPresetDataGenerator->buildItemPresetData($accountPermission)->mutate(['fixed' => $fixed]);

        $this->itemPresetService->expects($this->once())
                                ->method('getForCurrentUser')
                                ->with('account.permission')
                                ->willReturn($itemPreset);

        if ($fixed === 1) {
            // The service excludes the current user/group from the preset lists
            // (array_diff against the logged-in user's id/userGroupId), so the
            // expectations must apply the same exclusion. Reading the raw preset
            // lists made the test flaky: it failed whenever the faker-generated
            // user id/userGroupId happened to collide with a value in the list.
            $userData = $this->context->getUserData();
            $usersView = array_diff($accountPermission->getUsersView(), [$userData->id]);
            $usersEdit = array_diff($accountPermission->getUsersEdit(), [$userData->id]);
            $userGroupsView = array_diff($accountPermission->getUserGroupsView(), [$userData->userGroupId]);
            $userGroupsEdit = array_diff($accountPermission->getUserGroupsEdit(), [$userData->userGroupId]);

            $this->accountToUserRepository
                ->expects($this->exactly(2))
                ->method('addByType')
                ->with(
                    ...self::withConsecutive(
                    [100, $usersView, false],
                    [100, $usersEdit, true]
                )
                );

            $this->accountToUserGroupRepository
                ->expects($this->exactly(2))
                ->method('addByType')
                ->with(
                    ...self::withConsecutive(
                    [100, $userGroupsView, false],
                    [100, $userGroupsEdit, true]
                )
                );
        } else {
            $this->accountToUserRepository
                ->expects($this->never())
                ->method('addByType');

            $this->accountToUserGroupRepository
                ->expects($this->never())
                ->method('addByType');
        }

        $this->accountPreset->addPresetPermissions(100);
    }

    /**
     * @throws ConstraintException
     * @throws SPException
     * @throws QueryException
     */
    public function testAddPresetPermissionsWithNull()
    {
        $this->itemPresetService->expects($this->once())
                                ->method('getForCurrentUser')
                                ->with('account.permission')
                                ->willReturn(null);

        $this->accountToUserRepository
            ->expects($this->never())
            ->method('addByType');

        $this->accountToUserGroupRepository
            ->expects($this->never())
            ->method('addByType');

        $this->accountPreset->addPresetPermissions(100);
    }

    /**
     * A "fixed" preset whose serialized data is NULL (or fails to deserialize) must be
     * treated as if no preset applied at all: the block is skipped rather than
     * dereferencing a null hydrated preset.
     *
     * @throws ConstraintException
     * @throws SPException
     * @throws QueryException
     */
    public function testAddPresetPermissionsWithNullData()
    {
        $itemPreset = new ItemPreset([
                                          'id' => self::$faker->randomNumber(3),
                                          'type' => self::$faker->colorName(),
                                          'userId' => self::$faker->randomNumber(3),
                                          'userGroupId' => self::$faker->randomNumber(3),
                                          'userProfileId' => self::$faker->randomNumber(3),
                                          'fixed' => 1,
                                          'priority' => self::$faker->randomNumber(3),
                                          'data' => null,
                                      ]);

        $this->itemPresetService->expects($this->once())
                                ->method('getForCurrentUser')
                                ->with('account.permission')
                                ->willReturn($itemPreset);

        $this->accountToUserRepository
            ->expects($this->never())
            ->method('addByType');

        $this->accountToUserGroupRepository
            ->expects($this->never())
            ->method('addByType');

        $this->accountPreset->addPresetPermissions(100);
    }

    private function buildPasswordPresetWithExpireDays(int $expireDays): Password
    {
        return new Password(
            self::$faker->numberBetween(1, 12),
            self::$faker->boolean(),
            self::$faker->boolean(),
            self::$faker->boolean(),
            self::$faker->boolean(),
            self::$faker->boolean(),
            self::$faker->boolean(),
            $expireDays,
            self::$faker->randomNumber(3),
            self::$faker->regexify('abc123')
        );
    }

    /**
     * A preset naming a user who has since been deleted still saves the account.
     *
     * The permission preset keeps its user and group ids inside a serialized blob, and no foreign
     * key reaches in there — the one on ItemPreset covers the preset's own scope columns, not its
     * contents. So deleting a user named in a fixed preset is allowed, and the ids AccountToUser
     * *does* have a foreign key on then fail on the next insert: error 1452, raised inside
     * Account::create()'s transaction, rolling the whole save back. Every account create and edit
     * by anybody in that preset's scope, until an administrator worked out which preset to edit.
     *
     * The ones that still exist are applied; the stale one is dropped.
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    #[Test]
    public function testAddPresetPermissionsSkipsAUserThatNoLongerExists()
    {
        $accountPermission = new AccountPermission(
            usersView: [11, 12],
            usersEdit: [],
            userGroupsView: [],
            userGroupsEdit: []
        );

        $this->itemPresetService
            ->expects(self::once())
            ->method('getForCurrentUser')
            ->with('account.permission')
            ->willReturn(
                ItemPresetDataGenerator::factory()
                                       ->buildItemPresetData($accountPermission)
                                       ->mutate(['fixed' => 1])
            );

        // 12 has been deleted since the preset named it.
        $this->deletedIds = [12];

        $this->accountToUserRepository
            ->expects(self::once())
            ->method('addByType')
            ->with(100, [11], false);

        $this->accountPreset->addPresetPermissions(100);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $configData = $this->config->getConfigData();
        $configData->setAccountExpireEnabled(true);

        $this->itemPresetService = $this->createMock(ItemPresetService::class);
        $this->passwordValidator = $this->createMock(PasswordValidator::class);
        $this->accountToUserGroupRepository = $this->createMock(AccountToUserGroupRepository::class);
        $this->accountToUserRepository = $this->createMock(AccountToUserRepository::class);
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->userGroupRepository = $this->createMock(UserGroupRepository::class);

        // Every id the preset names still exists unless a test puts one in $deletedIds, which is
        // the ordinary case — the filter is there for the one where it does not. One stub rather
        // than a per-test override, because the first stub registered is the one that answers.
        $echo = fn(array $ids): array => array_values(array_diff($ids, $this->deletedIds));

        $this->userRepository->method('getExistingIds')->willReturnCallback($echo);
        $this->userGroupRepository->method('getExistingIds')->willReturnCallback($echo);

        $this->accountPreset =
            new AccountPreset(
                $this->application,
                $this->itemPresetService,
                $this->accountToUserGroupRepository,
                $this->accountToUserRepository,
                $configData,
                $this->passwordValidator,
                $this->userRepository,
                $this->userGroupRepository
            );
    }

    /**
     * An edit that does not mention the expiry does not renew it.
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCheckPasswordExpiryDoesNotInventOne(): void
    {
        $this->itemPresetService->method('getForCurrentUser')->willReturn(
            ItemPresetDataGenerator::factory()
                                   ->buildItemPresetData($this->buildPasswordPresetWithExpireDays(10))
                                   ->mutate(['fixed' => 1])
        );

        $out = $this->accountPreset->checkPasswordExpiry(
            AccountDataGenerator::factory()->buildAccountUpdateDto()->mutate(['passDateChange' => null])
        );

        self::assertNull($out->passDateChange);
    }

    /**
     * A new account that says nothing about its expiry, as the imported ones do, gets the limit.
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testCheckPasswordExpiryLimitsANewAccountWithoutOne(): void
    {
        $itemPreset = ItemPresetDataGenerator::factory()
            ->buildItemPresetData($this->buildPasswordPresetWithExpireDays(10))
            ->mutate(['fixed' => 1]);

        $this->itemPresetService->method('getForCurrentUser')->willReturn($itemPreset);

        $out = $this->accountPreset->checkPasswordExpiry(
            AccountDataGenerator::factory()->buildAccountCreateDto()->mutate(['passDateChange' => null])
        );

        self::assertGreaterThan(time(), $out->passDateChange);
    }

    /**
     * A linked account has no password of its own to hold to the policy.
     */
    public function testCheckPasswordPresetLeavesOutALinkedAccount(): void
    {
        $itemPresetDataGenerator = ItemPresetDataGenerator::factory();

        $this->itemPresetService
            ->method('getForCurrentUser')
            ->willReturn(
                $itemPresetDataGenerator->buildItemPresetData($itemPresetDataGenerator->buildPassword())
                                        ->mutate(['fixed' => 1])
            );
        $this->passwordValidator
            ->method('validate')
            ->willThrowException(new ValidationException('test'));

        $accountDto = AccountDataGenerator::factory()
                                          ->buildAccountCreateDto()
                                          ->mutate(['parentId' => 10, 'pass' => '']);

        self::assertSame($accountDto, $this->accountPreset->checkPasswordPreset($accountDto));
    }

    /**
     * A password that is sent is checked all the same.
     */
    public function testCheckPasswordPresetChecksThePasswordSentForALinkedAccount(): void
    {
        $itemPresetDataGenerator = ItemPresetDataGenerator::factory();

        $this->itemPresetService
            ->method('getForCurrentUser')
            ->willReturn(
                $itemPresetDataGenerator->buildItemPresetData($itemPresetDataGenerator->buildPassword())
                                        ->mutate(['fixed' => 1])
            );
        $this->passwordValidator
            ->expects(self::once())
            ->method('validate');

        $this->accountPreset->checkPasswordPreset(
            AccountDataGenerator::factory()->buildAccountCreateDto()->mutate(['parentId' => 10])
        );
    }
}
