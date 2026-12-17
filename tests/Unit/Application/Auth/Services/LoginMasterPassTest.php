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

namespace SP\Tests\Unit\Application\Auth\Services;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Core\Exceptions\ContextException;
use SP\Domain\Auth\Dtos\UserLoginDto;
use SP\Domain\Auth\Services\AuthException;
use SP\Application\Auth\Services\LoginMasterPass;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Application\Crypt\Ports\TemporaryMasterPassService;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Security\Dtos\TrackRequest;
use SP\Application\Security\Ports\TrackService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Dtos\UserMasterPassDto;
use SP\Application\User\Ports\UserMasterPassService;
use SP\Domain\User\Services\UserMasterPassStatus;
use SP\Tests\Support\Generators\UserDataGenerator;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class LoginMasterPassTest
 */
#[Group('unitary')]
#[AllowMockObjectsWithoutExpectations]
class LoginMasterPassTest extends UnitaryTestCase
{

    private TrackService|MockObject          $trackService;
    private RequestService|MockObject        $request;
    private MockObject|UserMasterPassService $userMasterPassService;
    private MockObject|TemporaryMasterPassService $temporaryMasterPassService;
    private LoginMasterPass                       $loginMasterPass;

    public static function wrongStatusDataProvider(): array
    {
        return [
            [UserMasterPassStatus::NotSet],
            [UserMasterPassStatus::Changed],
            [UserMasterPassStatus::Invalid],
        ];
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    public function testLoadMasterPass()
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData());
        $userLoginDto = new UserLoginDto('a_user', 'a_password');

        $this->request
            ->expects($this->exactly(2))
            ->method('analyzeEncrypted')
            ->with(...self::withConsecutive(['mpass'], ['oldpass']))
            ->willReturn('');

        $userMasterPassDto = new UserMasterPassDto(UserMasterPassStatus::Ok);

        $this->userMasterPassService
            ->expects($this->once())
            ->method('load')
            ->with($userLoginDto, $userDto)
            ->willReturn($userMasterPassDto);

        $this->loginMasterPass->loadMasterPass($userLoginDto, $userDto);
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    #[DataProvider('wrongStatusDataProvider')]
    public function testLoadMasterPassWithWrongPassword(UserMasterPassStatus $userMasterPassStatus)
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData());
        $userLoginDto = new UserLoginDto('a_user', 'a_password');

        $this->request
            ->expects($this->exactly(2))
            ->method('analyzeEncrypted')
            ->with(...self::withConsecutive(['mpass'], ['oldpass']))
            ->willReturn('');

        $userMasterPassDto = new UserMasterPassDto($userMasterPassStatus);

        $this->userMasterPassService
            ->expects($this->once())
            ->method('load')
            ->with($userLoginDto, $userDto)
            ->willReturn($userMasterPassDto);

        $this->trackService
            ->expects($this->once())
            ->method('add');

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('The Master Password either is not saved or is wrong');

        $this->loginMasterPass->loadMasterPass($userLoginDto, $userDto);
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    public function testLoadMasterPassWithPreviousNeeded()
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData());
        $userLoginDto = new UserLoginDto('a_user', 'a_password');

        $this->request
            ->expects($this->exactly(2))
            ->method('analyzeEncrypted')
            ->with(...self::withConsecutive(['mpass'], ['oldpass']))
            ->willReturn('');

        $userMasterPassDto = new UserMasterPassDto(UserMasterPassStatus::CheckOld);

        $this->userMasterPassService
            ->expects($this->once())
            ->method('load')
            ->with($userLoginDto, $userDto)
            ->willReturn($userMasterPassDto);

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('Your previous password is needed');

        $this->loginMasterPass->loadMasterPass($userLoginDto, $userDto);
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    public function testLoadMasterPassWithTemporary()
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData());
        $userLoginDto = new UserLoginDto('a_user', 'a_password');

        $this->request
            ->expects($this->exactly(2))
            ->method('analyzeEncrypted')
            ->with(...self::withConsecutive(['mpass'], ['oldpass']))
            ->willReturn('a_key', '');

        $this->temporaryMasterPassService
            ->expects($this->once())
            ->method('checkKey')
            ->with('a_key')
            ->willReturn(true);

        $this->temporaryMasterPassService
            ->expects($this->once())
            ->method('getUsingKey')
            ->with('a_key')
            ->willReturn('a_master_pass');

        $userMasterPassDto = new UserMasterPassDto(UserMasterPassStatus::Ok);

        // What was typed is tried as the real master password first, and it is not.
        $this->userMasterPassService
            ->expects($this->exactly(2))
            ->method('updateOnLogin')
            ->willReturnCallback(
                function (string $masterPass, UserLoginDto $login, int $id) use ($userDto, $userMasterPassDto) {
                    $this->assertEquals(new UserLoginDto($userDto->login, 'a_password'), $login);
                    $this->assertSame($userDto->id, $id);

                    return $masterPass === 'a_master_pass'
                        ? $userMasterPassDto
                        : new UserMasterPassDto(UserMasterPassStatus::Invalid);
                }
            );

        $this->trackService
            ->expects($this->never())
            ->method('add');

        $this->loginMasterPass->loadMasterPass($userLoginDto, $userDto);
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    public function testLoadMasterPassWithTemporaryAndWrongKey()
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData());
        $userLoginDto = new UserLoginDto('a_user', 'a_password');

        $this->request
            ->expects($this->exactly(2))
            ->method('analyzeEncrypted')
            ->with(...self::withConsecutive(['mpass'], ['oldpass']))
            ->willReturn('a_key', '');

        $this->temporaryMasterPassService
            ->expects($this->once())
            ->method('checkKey')
            ->with('a_key')
            ->willReturn(false);

        $this->userMasterPassService
            ->method('updateOnLogin')
            ->willReturn(new UserMasterPassDto(UserMasterPassStatus::Invalid));

        $this->trackService
            ->expects($this->once())
            ->method('add');

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('Wrong master password');

        $this->loginMasterPass->loadMasterPass($userLoginDto, $userDto);
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    #[DataProvider('wrongStatusDataProvider')]
    public function testLoadMasterPassWithTemporaryAndInvalidStatus(UserMasterPassStatus $userMasterPassStatus)
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData());
        $userLoginDto = new UserLoginDto('a_user', 'a_password');

        $this->request
            ->expects($this->exactly(2))
            ->method('analyzeEncrypted')
            ->with(...self::withConsecutive(['mpass'], ['oldpass']))
            ->willReturn('a_key', '');

        $this->temporaryMasterPassService
            ->expects($this->once())
            ->method('checkKey')
            ->with('a_key')
            ->willReturn(true);

        $this->temporaryMasterPassService
            ->expects($this->once())
            ->method('getUsingKey')
            ->with('a_key')
            ->willReturn('a_master_pass');

        $userMasterPassDto = new UserMasterPassDto($userMasterPassStatus);

        // What was typed is tried as the real master password first, and it is not.
        $this->userMasterPassService
            ->expects($this->exactly(2))
            ->method('updateOnLogin')
            ->willReturnCallback(
                function (string $masterPass, UserLoginDto $login, int $id) use ($userDto, $userMasterPassDto) {
                    $this->assertEquals(new UserLoginDto($userDto->login, 'a_password'), $login);
                    $this->assertSame($userDto->id, $id);

                    return $masterPass === 'a_master_pass'
                        ? $userMasterPassDto
                        : new UserMasterPassDto(UserMasterPassStatus::Invalid);
                }
            );

        $this->trackService
            ->expects($this->once())
            ->method('add');

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('Wrong master password');

        $this->loginMasterPass->loadMasterPass($userLoginDto, $userDto);
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    public function testLoadMasterPassWithTemporaryAndException()
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData());
        $userLoginDto = new UserLoginDto('a_user', 'a_password');

        $this->request
            ->expects($this->exactly(2))
            ->method('analyzeEncrypted')
            ->with(...self::withConsecutive(['mpass'], ['oldpass']))
            ->willReturn('a_key', '');

        $this->temporaryMasterPassService
            ->expects($this->once())
            ->method('checkKey')
            ->with('a_key')
            ->willReturn(true);

        $this->temporaryMasterPassService
            ->expects($this->once())
            ->method('getUsingKey')
            ->with('a_key')
            ->willThrowException(CryptException::error('test'));

        $this->userMasterPassService
            ->expects($this->once())
            ->method('updateOnLogin')
            ->willReturn(new UserMasterPassDto(UserMasterPassStatus::Invalid));

        $this->trackService
            ->expects($this->never())
            ->method('add');

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Internal error');

        $this->loginMasterPass->loadMasterPass($userLoginDto, $userDto);
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    public function testLoadMasterPassWithOld()
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData());
        $userLoginDto = new UserLoginDto('a_user', 'a_password');

        $this->request
            ->expects($this->exactly(2))
            ->method('analyzeEncrypted')
            ->with(...self::withConsecutive(['mpass'], ['oldpass']))
            ->willReturn('', 'an_old_pass');

        $userMasterPassDto = new UserMasterPassDto(UserMasterPassStatus::Ok);

        $this->userMasterPassService
            ->expects($this->once())
            ->method('updateFromOldPass')
            ->with('an_old_pass', $userLoginDto, $userDto)
            ->willReturn($userMasterPassDto);

        $this->trackService
            ->expects($this->never())
            ->method('add');

        $this->loginMasterPass->loadMasterPass($userLoginDto, $userDto);
    }

    /**
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    #[DataProvider('wrongStatusDataProvider')]
    public function testLoadMasterPassWithOldAndWrongStatus(UserMasterPassStatus $userMasterPassStatus)
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData());
        $userLoginDto = new UserLoginDto('a_user', 'a_password');

        $this->request
            ->expects($this->exactly(2))
            ->method('analyzeEncrypted')
            ->with(...self::withConsecutive(['mpass'], ['oldpass']))
            ->willReturn('', 'an_old_pass');

        $userMasterPassDto = new UserMasterPassDto($userMasterPassStatus);

        $this->userMasterPassService
            ->expects($this->once())
            ->method('updateFromOldPass')
            ->with('an_old_pass', $userLoginDto, $userDto)
            ->willReturn($userMasterPassDto);

        $this->trackService
            ->expects($this->once())
            ->method('add');

        $this->expectException(AuthException::class);
        $this->expectExceptionMessage('Wrong master password');

        $this->loginMasterPass->loadMasterPass($userLoginDto, $userDto);
    }


    /**
     * @throws Exception
     * @throws ContextException
     * @throws InvalidArgumentException
     * @throws SPException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->trackService = $this->createMock(TrackService::class);
        $this->trackService
            ->expects($this->atLeast(1))
            ->method('buildTrackRequest')
            // Every part of the sign-in flow counts into one bucket: keyed per class, a wrong
            // password went into a bucket that nothing ever read.
            ->with('login')
            ->willReturn(
                new TrackRequest(
                    self::$faker->unixTime(),
                    self::$faker->colorName(),
                    self::$faker->ipv4(),
                    self::$faker->randomNumber(2)
                )
            );

        $this->request = $this->createMock(RequestService::class);
        $this->userMasterPassService = $this->createMock(UserMasterPassService::class);
        $this->temporaryMasterPassService = $this->createMock(TemporaryMasterPassService::class);

        $this->loginMasterPass = new LoginMasterPass(
            $this->application,
            $this->trackService,
            $this->request,
            $this->userMasterPassService,
            $this->temporaryMasterPassService
        );
    }

    /**
     * Signing in as "Ana" when the user is stored as "ana" leaves the master password under a key
     * made with "ana", so it can be read however the login is typed the next time.
     *
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    public function testLoadMasterPassMakesTheKeyWithTheStoredLogin()
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData())->mutate(['login' => 'ana']);
        $userLoginDto = new UserLoginDto('Ana', 'a_password');

        $this->request->method('analyzeEncrypted')->willReturn('');
        $this->userMasterPassService
            ->method('load')
            ->willReturn(new UserMasterPassDto(UserMasterPassStatus::Ok, 'a_master_pass'));
        $this->userMasterPassService
            ->expects($this->once())
            ->method('updateOnLogin')
            ->with('a_master_pass', new UserLoginDto('ana', 'a_password'), $userDto->id)
            ->willReturn(new UserMasterPassDto(UserMasterPassStatus::Ok));

        $this->loginMasterPass->loadMasterPass($userLoginDto, $userDto);
    }

    /**
     * After the master password is changed everybody is asked for the new one, so it has to be
     * accepted. Only a temporary one was, and nobody could sign in. Nor does it spend the attempts
     * of a temporary password that is out there.
     *
     * @throws AuthException
     * @throws ServiceException
     * @throws SPException
     */
    public function testLoadMasterPassWithTheRealOne(): void
    {
        $userDto = UserDto::fromModel(UserDataGenerator::factory()->buildUserData());

        $this->request->method('analyzeEncrypted')
            ->willReturnCallback(static fn(string $param) => $param === 'mpass' ? 'the_new_one' : '');

        $this->temporaryMasterPassService->expects($this->never())->method('checkKey');
        $this->trackService->expects($this->never())->method('add');

        $this->userMasterPassService
            ->expects($this->once())
            ->method('updateOnLogin')
            ->with('the_new_one', new UserLoginDto($userDto->login, 'a_password'), $userDto->id)
            ->willReturn(new UserMasterPassDto(UserMasterPassStatus::Ok));

        $this->loginMasterPass->loadMasterPass(new UserLoginDto('a_user', 'a_password'), $userDto);
    }
}
