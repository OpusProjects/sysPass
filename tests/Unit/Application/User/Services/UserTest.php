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

namespace SP\Tests\Unit\Application\User\Services;

use SP\Application\User\Ports\UserPassRecoverService;
use Closure;
use JsonException;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Crypt\Hash;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\User\Dtos\UserLoginRequest;
use SP\Domain\User\Dtos\UserMasterPassDto;
use SP\Domain\User\Models\User as UserModel;
use SP\Application\User\Ports\UserMasterPassService;
use SP\Domain\User\Ports\UserRepository;
use SP\Application\User\Services\User;
use SP\Domain\User\Services\UserMasterPassStatus;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Domain\Core\Exceptions\FileException;
use SP\Tests\Support\Generators\UserDataGenerator;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class UserTest
 */
#[Group('unitary')]
#[AllowMockObjectsWithoutExpectations]
class UserTest extends UnitaryTestCase
{

    private MockObject|UserRepository        $userRepository;
    private MockObject|UserMasterPassService $userMasterPassService;
    private UserPassRecoverService|MockObject $userPassRecoverService;
    private User                             $user;

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testSearch()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $itemSearchData = new ItemSearchDto(
            self::$faker->text(),
            self::$faker->randomNumber(2),
            self::$faker->randomNumber(2)
        );

        $queryResult = new QueryResult([$user]);

        $this->userRepository
            ->expects($this->once())
            ->method('search')
            ->with($itemSearchData)
            ->willReturn($queryResult);

        $this->assertEquals($queryResult, $this->user->search($itemSearchData));
    }

    /**
     * @throws SPException
     */
    public function testGetById()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $queryResult = new QueryResult([$user]);

        $this->userRepository
            ->expects($this->once())
            ->method('getById')
            ->with(100)
            ->willReturn($queryResult);

        $this->assertEquals($user, $this->user->getById(100));
    }

    /**
     * @throws SPException
     */
    public function testGetByIdWithNoItems()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('getById')
            ->with(100)
            ->willReturn(new QueryResult());

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('User does not exist');

        $this->user->getById(100);
    }


    /**
     * @throws ConstraintException
     * @throws JsonException
     * @throws QueryException
     */
    public function testUpdatePreferencesById()
    {
        $userPreferences = UserDataGenerator::factory()->buildUserPreferencesData();

        $this->userRepository
            ->expects($this->once())
            ->method('updatePreferencesById')
            ->with(100, $userPreferences)
            ->willReturn(10);

        $out = $this->user->updatePreferencesById(100, $userPreferences);

        $this->assertEquals(10, $out);
    }

    /**
     * A user whose row is no longer there has not had their preferences saved, and saying so beats
     * reporting success — the caller refreshes the session with what it thinks was stored, so
     * without this the page looks right until the next sign-in throws it away.
     *
     * @throws Exception
     * @throws ServiceException
     */
    public function testUpdatePreferencesByIdOfAUserThatIsNotThereIsReported()
    {
        $userPreferences = UserDataGenerator::factory()->buildUserPreferencesData();

        $this->userRepository
            ->expects($this->once())
            ->method('updatePreferencesById')
            ->with(100, $userPreferences)
            ->willReturn(0);

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while updating the preferences');

        $this->user->updatePreferencesById(100, $userPreferences);
    }

    public function testGetAll()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $queryResult = new QueryResult([$user]);

        $this->userRepository
            ->expects($this->once())
            ->method('getAll')
            ->willReturn($queryResult);

        $this->assertEquals([$user], $this->user->getAll());
    }

    /**
     * @throws ConstraintException
     * @throws ServiceException
     * @throws QueryException
     */
    public function testDeleteByIdBatch()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('deleteByIdBatch')
            ->with([100, 200, 300])
            ->willReturn(new QueryResult(null, 3));

        $this->assertEquals(3, $this->user->deleteByIdBatch([100, 200, 300]));
    }

    /**
     * @throws ConstraintException
     * @throws ServiceException
     * @throws QueryException
     */
    public function testDeleteByIdBatchWithException()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('deleteByIdBatch')
            ->with([100, 200, 300])
            ->willReturn(new QueryResult());

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while deleting the users');

        $this->user->deleteByIdBatch([100, 200, 300]);
    }

    /**
     * @throws ServiceException
     * @throws SPException
     */
    public function testCreateWithMasterPass()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $userMasterPassDto = new UserMasterPassDto(
            UserMasterPassStatus::Ok,
            'a_master_pass',
            'a_crypt_master_pass',
            'a_secured_key'
        );

        $this->userMasterPassService
            ->expects($this->once())
            ->method('create')
            ->with('a_master_pass', $user->getLogin(), 'a_password')
            ->willReturn($userMasterPassDto);

        $this->userRepository
            ->expects($this->once())
            ->method('create')
            ->with(
                self::callback(static function (UserModel $targetUser) use ($user) {
                    $targetUserProps = $targetUser->toArray(null, ['mPass', 'mKey', 'pass', 'lastUpdateMPass']);
                    $userProps = $user->toArray(null, ['mPass', 'mKey', 'pass', 'lastUpdateMPass']);

                    return $targetUser->getMPass() === 'a_crypt_master_pass'
                           && $targetUser->getMKey() === 'a_secured_key'
                           && Hash::checkHashKey('a_password', $targetUser->getPass())
                           && $targetUserProps === $userProps;
                })
            )
            ->willReturn(new QueryResult(null, 0, 10));

        $this->user->createWithMasterPass($user, 'a_password', 'a_master_pass');
    }

    public function testGetUserEmailForAll()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $this->userRepository
            ->expects($this->once())
            ->method('getUserEmail')
            ->willReturn(new QueryResult([$user]));

        $this->assertEquals([$user], $this->user->getUserEmailForAll());
    }

    /**
     * @throws ConstraintException
     * @throws ServiceException
     * @throws QueryException
     */
    public function testUpdatePass()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('updatePassById')
            ->with(
                self::callback(static function (UserModel $user) {
                    return $user->getId() === 100
                           && Hash::checkHashKey('a_password', $user->getPass())
                           && $user->isChangedPass() === true
                           && $user->isChangePass() === false;
                })
            )
            ->willReturn(1);

        $this->user->updatePass(100, 'a_password');
    }

    /**
     * Changing a password spends every reset link outstanding for that user.
     *
     * `toggleUsedByHash()` consumes only the token being redeemed, and nothing consumed the rest,
     * so up to three (`MAX_PASS_RECOVER_LIMIT`) stayed live for up to an hour. Somebody holding a
     * reset link they should not have — a forwarded mail, a shared machine — kept a working "set
     * this account's password" capability across the very action taken in response, whether by the
     * user or by an administrator.
     *
     * Asserted here rather than in the two controllers because `updatePass()` is the one method
     * both the administrator's edit and the completion of a reset go through.
     *
     * @throws ConstraintException
     * @throws ServiceException
     * @throws QueryException
     */
    public function testUpdatePassSpendsTheUsersOutstandingResetTokens()
    {
        $this->userRepository->expects($this->once())->method('updatePassById')->willReturn(1);

        $this->userPassRecoverService
            ->expects($this->once())
            ->method('toggleUsedByUserId')
            ->with(100)
            ->willReturn(2);

        $this->user->updatePass(100, 'a_password');
    }

    /**
     * ...and a password that was not changed spends nothing. Without this the assertion above
     * would also be satisfied by revoking a user's links on a write that failed.
     *
     * @throws ConstraintException
     * @throws ServiceException
     * @throws QueryException
     */
    public function testAFailedPasswordChangeSpendsNoResetToken()
    {
        $this->userRepository->expects($this->once())->method('updatePassById')->willReturn(0);

        $this->userPassRecoverService->expects($this->never())->method('toggleUsedByUserId');

        $this->expectException(ServiceException::class);

        $this->user->updatePass(100, 'a_password');
    }

    /**
     * @throws ConstraintException
     * @throws ServiceException
     * @throws QueryException
     */
    public function testUpdatePassWithException()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('updatePassById')
            ->willReturn(0);

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while updating the password');

        $this->user->updatePass(100, 'a_password');
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testGetUserEmailForGroup()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $this->userRepository
            ->expects($this->once())
            ->method('getUserEmailForGroup')
            ->with(100)
            ->willReturn(new QueryResult([$user]));

        $this->assertEquals([$user], $this->user->getUserEmailForGroup(100));
    }

    /**
     * @throws FileException
     * @throws SPException
     */
    public function testCreateOnLoginWithLdap()
    {
        $userLoginRequest = new UserLoginRequest(
            self::$faker->userName(),
            self::$faker->password(),
            self::$faker->name(),
            self::$faker->email(),
            true
        );

        $configData = $this->config->getConfigData();
        $configData->setLdapDefaultGroup(100);
        $configData->setLdapDefaultProfile(200);

        $this->config->save($configData);

        $this->userRepository
            ->expects($this->once())
            ->method('create')
            ->with(
                self::callback(static function (UserModel $user) use ($userLoginRequest) {
                    return $user->getLogin() === $userLoginRequest->getLogin()
                           && $user->getName() === $userLoginRequest->getName()
                           && Hash::checkHashKey($userLoginRequest->getPassword(), $user->getPass())
                           && $user->getEmail() === $userLoginRequest->getEmail()
                           && $user->isLdap() === $userLoginRequest->getisLdap()
                           && $user->getUserGroupId() === 100
                           && $user->getUserProfileId() === 200;
                })
            );

        $this->user->createOnLogin($userLoginRequest);
    }

    /**
     * @throws FileException
     * @throws SPException
     */
    public function testCreateOnLoginWithNoLdap()
    {
        $userLoginRequest = new UserLoginRequest(
            self::$faker->userName(),
            self::$faker->password(),
            self::$faker->name(),
            self::$faker->email(),
            false
        );

        $configData = $this->config->getConfigData();
        $configData->setSsoDefaultGroup(101);
        $configData->setSsoDefaultProfile(201);

        $this->config->save($configData);

        $this->userRepository
            ->expects($this->once())
            ->method('create')
            ->with(
                self::callback(static function (UserModel $user) use ($userLoginRequest) {
                    return $user->getLogin() === $userLoginRequest->getLogin()
                           && $user->getName() === $userLoginRequest->getName()
                           && Hash::checkHashKey($userLoginRequest->getPassword(), $user->getPass())
                           && $user->getEmail() === $userLoginRequest->getEmail()
                           && $user->isLdap() === $userLoginRequest->getisLdap()
                           && $user->getUserGroupId() === 101
                           && $user->getUserProfileId() === 201;
                })
            );

        $this->user->createOnLogin($userLoginRequest);
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function testGetByLogin()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $this->userRepository
            ->expects($this->once())
            ->method('getByLogin')
            ->with('a_login')
            ->willReturn(new QueryResult([$user]));

        $this->assertEquals($user, $this->user->getByLogin('a_login'));
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function testGetByLoginWithException()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $this->userRepository
            ->expects($this->once())
            ->method('getByLogin')
            ->with('a_login')
            ->willReturn(new QueryResult());

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('User not found');

        $this->user->getByLogin('a_login');
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function testUpdateLastLoginById()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('updateLastLoginById')
            ->with(100)
            ->willReturn(10);

        $this->user->updateLastLoginById(100);
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function testUpdateLastLoginByIdWithException()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('updateLastLoginById')
            ->with(100)
            ->willReturn(0);

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('User not found');

        $this->user->updateLastLoginById(100);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testCheckExistsByLogin()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('checkExistsByLogin')
            ->with('a_login')
            ->willReturn(true);

        $this->assertTrue($this->user->checkExistsByLogin('a_login'));
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testCheckExistsByLoginWithFalse()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('checkExistsByLogin')
            ->with('a_login')
            ->willReturn(false);

        $this->assertFalse($this->user->checkExistsByLogin('a_login'));
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function testDelete()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('delete')
            ->with(100)
            ->willReturn(new QueryResult(null, 1));

        $this->user->delete(100);
    }

    /**
     * @throws ConstraintException
     * @throws NoSuchItemException
     * @throws QueryException
     */
    public function testDeleteWithNoResult()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('delete')
            ->with(100)
            ->willReturn(new QueryResult());

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('User not found');

        $this->user->delete(100);
    }

    /**
     * @throws SPException
     */
    public function testCreate()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $this->userRepository
            ->expects($this->once())
            ->method('create')
            ->with(
                self::callback(static function (UserModel $input) use ($user) {
                    return $input->toArray(null, ['pass']) === $user->toArray(null, ['pass'])
                           && Hash::checkHashKey($user->getPass(), $input->getPass());
                })
            )
            ->willReturn(new QueryResult(null, 0, 10));

        $this->assertEquals(10, $this->user->create($user));
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdateOnLoginWithLdap()
    {
        $userLoginRequest = new UserLoginRequest(
            self::$faker->userName(),
            self::$faker->password(),
            self::$faker->name(),
            self::$faker->email(),
            true
        );

        $this->userRepository
            ->expects($this->once())
            ->method('updateOnLogin')
            ->with(
                self::callback(static function (UserModel $user) use ($userLoginRequest) {
                    return $user->getLogin() === $userLoginRequest->getLogin()
                           && $user->getName() === $userLoginRequest->getName()
                           && Hash::checkHashKey($userLoginRequest->getPassword(), $user->getPass())
                           && $user->getEmail() === $userLoginRequest->getEmail()
                           && $user->isLdap() === $userLoginRequest->getisLdap();
                })
            );

        $this->user->updateOnLogin($userLoginRequest);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdateOnLoginWithNoLdap()
    {
        $userLoginRequest = new UserLoginRequest(
            self::$faker->userName(),
            self::$faker->password(),
            self::$faker->name(),
            self::$faker->email(),
            false
        );

        $this->userRepository
            ->expects($this->once())
            ->method('updateOnLogin')
            ->with(
                self::callback(static function (UserModel $user) use ($userLoginRequest) {
                    return $user->getLogin() === $userLoginRequest->getLogin()
                           && $user->getName() === $userLoginRequest->getName()
                           && Hash::checkHashKey($userLoginRequest->getPassword(), $user->getPass())
                           && $user->getEmail() === $userLoginRequest->getEmail()
                           && $user->isLdap() === $userLoginRequest->getisLdap();
                })
            );

        $this->user->updateOnLogin($userLoginRequest);
    }

    public function testGetUserEmailById()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $this->userRepository
            ->expects($this->once())
            ->method('getUserEmailById')
            ->with([100, 200])
            ->willReturn(new QueryResult([$user]));

        $out = $this->user->getUserEmailById([100, 200]);

        $this->assertEquals([$user], $out);
    }

    /**
     * @throws ServiceException
     * @throws ConstraintException
     * @throws DuplicatedItemException
     * @throws QueryException
     */
    public function testUpdate()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $this->userRepository
            ->expects($this->once())
            ->method('update')
            ->with($user)
            ->willReturn(10);

        $this->user->update($user);
    }

    /**
     * @throws ServiceException
     * @throws ConstraintException
     * @throws DuplicatedItemException
     * @throws QueryException
     */
    public function testUpdateWithException()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $this->userRepository
            ->expects($this->once())
            ->method('update')
            ->with($user)
            ->willReturn(0);

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Error while updating the user');

        $this->user->update($user);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testGetUsageForUser()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('getUsageForUser')
            ->with(100)
            ->willReturn(new QueryResult([1]));

        $out = $this->user->getUsageForUser(100);

        $this->assertEquals([1], $out);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->userRepository = $this->createMock(UserRepository::class);
        // Runs the closure, as the real one does around its transaction.
        $this->userRepository
            ->method('transactionAware')
            ->willReturnCallback(static fn(Closure $closure, object $newThis): mixed => $closure->call($newThis));
        $this->userMasterPassService = $this->createMock(UserMasterPassService::class);

        $this->userPassRecoverService = $this->createMock(UserPassRecoverService::class);

        // The administrator's path, unless a test says otherwise: only an administrator may act
        // on another administrator, so a caller who is not one reads the target first.
        $this->context->setUserData($this->context->getUserData()->mutate(['isAdminApp' => true]));

        $this->user = new User(
            $this->application,
            $this->userRepository,
            $this->userMasterPassService,
            $this->userPassRecoverService
        );
    }

    /**
     * A user manager who is not an administrator is shown no administrators, and could still
     * delete one, edit one — clearing the administrator flags, which the form keeps only for a
     * caller who is an administrator — or reset one's password, by posting the id.
     */
    private function signInAsAUserManagerWhoIsNotAnAdministrator(): void
    {
        $this->context->setUserData(
            $this->context->getUserData()->mutate(['id' => 10, 'isAdminApp' => false])
        );
    }

    private function givenTheTargetIs(int $id, bool $isAdminApp): void
    {
        $this->userRepository
            ->method('getById')
            ->with($id)
            ->willReturn(new QueryResult([new UserModel(['id' => $id, 'isAdminApp' => $isAdminApp])]));
    }

    public function testAManagerWhoIsNotAnAdministratorCannotDeleteAnAdministrator(): void
    {
        $this->signInAsAUserManagerWhoIsNotAnAdministrator();
        $this->givenTheTargetIs(100, true);

        $this->userRepository->expects(self::never())->method('delete');

        $this->expectException(NoSuchItemException::class);
        $this->expectExceptionMessage('User not found');

        $this->user->delete(100);
    }

    public function testAManagerWhoIsNotAnAdministratorCannotBatchDeleteAnAdministrator(): void
    {
        $this->signInAsAUserManagerWhoIsNotAnAdministrator();
        $this->givenTheTargetIs(100, true);

        $this->userRepository->expects(self::never())->method('deleteByIdBatch');

        $this->expectException(NoSuchItemException::class);

        $this->user->deleteByIdBatch([100]);
    }

    public function testAManagerWhoIsNotAnAdministratorCannotEditAnAdministrator(): void
    {
        $this->signInAsAUserManagerWhoIsNotAnAdministrator();
        $this->givenTheTargetIs(100, true);

        $this->userRepository->expects(self::never())->method('update');

        $this->expectException(NoSuchItemException::class);

        $this->user->update(new UserModel(['id' => 100, 'isAdminApp' => false]));
    }

    public function testAManagerWhoIsNotAnAdministratorCanStillManageOtherUsers(): void
    {
        $this->signInAsAUserManagerWhoIsNotAnAdministrator();
        $this->givenTheTargetIs(100, false);

        $this->userRepository->expects(self::once())->method('delete')->willReturn(new QueryResult(null, 1));

        $this->user->delete(100);
    }

    /**
     * Nothing stopped the last administrator being disabled, demoted or deleted, which leaves an
     * installation whose users nobody can manage without editing the database by hand.
     */
    public function testTheLastActiveAdministratorCannotBeDisabled(): void
    {
        $this->userRepository->method('getActiveAdminIdsForUpdate')->willReturn([100]);
        $this->userRepository->expects(self::never())->method('update');

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('At least one active application administrator is needed');

        $this->user->update(new UserModel(['id' => 100, 'isAdminApp' => true, 'isDisabled' => true]));
    }

    public function testTheLastActiveAdministratorCannotBeDemoted(): void
    {
        $this->userRepository->method('getActiveAdminIdsForUpdate')->willReturn([100]);
        $this->userRepository->expects(self::never())->method('update');

        $this->expectException(ServiceException::class);

        $this->user->update(new UserModel(['id' => 100, 'isAdminApp' => false, 'isDisabled' => false]));
    }

    public function testTheLastActiveAdministratorCannotBeDeleted(): void
    {
        $this->userRepository->method('getActiveAdminIdsForUpdate')->willReturn([100]);
        $this->userRepository->expects(self::never())->method('delete');

        $this->expectException(ServiceException::class);

        $this->user->delete(100);
    }

    public function testTheLastActiveAdministratorsCannotBeDeletedTogether(): void
    {
        $this->userRepository->method('getActiveAdminIdsForUpdate')->willReturn([100, 200]);
        $this->userRepository->expects(self::never())->method('deleteByIdBatch');

        $this->expectException(ServiceException::class);

        $this->user->deleteByIdBatch([100, 200, 300]);
    }

    public function testAnAdministratorCanBeDemotedWhileAnotherRemains(): void
    {
        $this->userRepository->method('getActiveAdminIdsForUpdate')->willReturn([100, 200]);
        $this->userRepository->expects(self::once())->method('update')->willReturn(1);

        $this->user->update(new UserModel(['id' => 100, 'isAdminApp' => false, 'isDisabled' => false]));
    }

    /**
     * A change that removes no administrator is never refused, even where there is none left —
     * otherwise an installation already without one could not manage anybody.
     */
    public function testAChangeThatRemovesNoAdministratorIsNeverRefused(): void
    {
        $this->userRepository->method('getActiveAdminIdsForUpdate')->willReturn([]);
        $this->userRepository->expects(self::once())->method('delete')->willReturn(new QueryResult(null, 1));

        $this->user->delete(300);
    }

    public function testAnyoneMayManageThemselvesWithoutTheTargetBeingRead(): void
    {
        $this->signInAsAUserManagerWhoIsNotAnAdministrator();

        $this->userRepository->expects(self::never())->method('getById');

        $this->user->assertManageable(10);
    }

    /**
     * The web server tells a login and no name, and a user without one cannot be stored.
     *
     * @throws SPException
     */
    public function testCreateOnLoginWithoutANameTakesTheLogin()
    {
        $this->userRepository
            ->expects($this->once())
            ->method('create')
            ->with(self::callback(static fn(UserModel $user) => $user->getName() === 'a_login'));

        $this->user->createOnLogin(new UserLoginRequest('a_login', 'a_password'));
    }
}
