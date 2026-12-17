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

namespace SP\Tests\Unit\Application\Crypt\Services;

use Closure;
use Dotenv\Repository\RepositoryInterface;
use Exception;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Application\Account\Ports\AccountMasterPasswordService;
use SP\Domain\Common\Ports\Repository;
use SP\Domain\Common\Services\ServiceException;
use SP\Application\Config\Ports\ConfigService;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\InvalidArgumentException;
use SP\Domain\Crypt\Dtos\UpdateMasterPassRequest;
use SP\Application\Crypt\Services\MasterPass;
use SP\Application\CustomField\Ports\CustomFieldCryptService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class MasterPassTest
 *
 */
#[Group('unitary')]
#[AllowMockObjectsWithoutExpectations]
class MasterPassTest extends UnitaryTestCase
{

    private ConfigService|MockObject                $configService;
    private AccountMasterPasswordService|MockObject $accountMasterPasswordService;
    private CustomFieldCryptService|MockObject      $customFieldCryptService;
    private MockObject|RepositoryInterface          $repository;
    private MasterPass                              $masterPass;

    public function testCheckUserUpdateMPassWithFutureTime()
    {
        $now = time();

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('lastupdatempass')
            ->willReturn((string)$now);

        $this->assertTrue($this->masterPass->checkUserUpdateMPass($now + 3600));
    }

    public function testCheckUserUpdateMPassWithPastTime()
    {
        $now = time();

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('lastupdatempass')
            ->willReturn((string)$now);

        $this->assertFalse($this->masterPass->checkUserUpdateMPass($now - 3600));
    }

    public function testCheckUserUpdateMPassWithEqualTime()
    {
        $now = time();

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('lastupdatempass')
            ->willReturn((string)$now);

        $this->assertTrue($this->masterPass->checkUserUpdateMPass($now));
    }

    public function testCheckUserUpdateMPassWithServiceError()
    {
        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('lastupdatempass')
            ->willThrowException(ServiceException::error('test'));

        $this->assertTrue($this->masterPass->checkUserUpdateMPass(time()));
    }

    public function testCheckUserUpdateMPassWithNoSuchItemError()
    {
        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('lastupdatempass')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->assertTrue($this->masterPass->checkUserUpdateMPass(time()));
    }

    public function testCheckMasterPassword()
    {
        $password = self::$faker->sha1();
        $hash = password_hash($password, PASSWORD_BCRYPT);

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('masterPwd')
            ->willReturn($hash);

        self::assertTrue($this->masterPass->checkMasterPassword($password));
    }

    public function testCheckMasterPasswordWithServiceError()
    {
        $password = self::$faker->sha1();

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('masterPwd')
            ->willThrowException(ServiceException::error('test'));

        self::assertFalse($this->masterPass->checkMasterPassword($password));
    }

    public function testCheckMasterPasswordWithNoSuchItemError()
    {
        $password = self::$faker->sha1();

        $this->configService
            ->expects(self::once())
            ->method('getByParam')
            ->with('masterPwd')
            ->willThrowException(NoSuchItemException::error('test'));

        self::assertFalse($this->masterPass->checkMasterPassword($password));
    }

    /**
     * @throws Exception
     */
    public function testChangeMasterPassword()
    {
        $hash = self::$faker->sha1();

        $this->repository
            ->expects(self::once())
            ->method('transactionAware')
            ->with(self::withResolveCallableCallback());

        $request = new UpdateMasterPassRequest('123', 'a_new_master_pass', $hash);

        $this->accountMasterPasswordService
            ->expects(self::once())
            ->method('updateMasterPassword')
            ->with($request);
        $this->accountMasterPasswordService
            ->expects(self::once())
            ->method('updateHistoryMasterPassword')
            ->with($request);
        $this->customFieldCryptService
            ->expects(self::once())
            ->method('updateMasterPassword')
            ->with($request);

        $this->configService
            ->expects(self::exactly(2))
            ->method('save')
            ->with(
                ...
                self::withConsecutive(['masterPwd', $request->getHash()], ['lastupdatempass', self::anything()])
            );

        $this->masterPass->changeMasterPassword($request);
    }

    /**
     * The stored hash is written inside the transaction, with the secrets it describes.
     *
     * The three re-encryption passes were already rolled back together, but the hash was saved
     * after the commit — so a failure in those two writes, or a process that stopped between them,
     * left every account, history row and custom field re-keyed to the new password while the
     * application went on believing the old one. `checkMasterPassword()` compares against that
     * hash, so the new password is refused and the old one opens nothing.
     *
     * Asserted by giving `transactionAware()` a double that never runs its closure: nothing inside
     * the transaction happens, so nothing at all should be written. With the hash saved afterwards
     * it is written regardless, which is exactly the state that outlives a rollback.
     *
     * @throws Exception
     */
    public function testTheStoredHashIsWrittenInsideTheTransaction(): void
    {
        $request = new UpdateMasterPassRequest('123', 'a_new_master_pass', self::$faker->sha1());

        // No withResolveCallableCallback(): the closure is handed over and never invoked.
        $this->repository
            ->expects(self::once())
            ->method('transactionAware');

        $this->configService
            ->expects(self::never())
            ->method('save');

        $this->masterPass->changeMasterPassword($request);
    }

    /**
     * Regression: when one of the re-key sub-services throws (simulating a partial
     * re-key failure), changeMasterPassword must propagate the exception and must NOT
     * advance the stored master-pass hash (i.e. configService->save must never be called).
     *
     * @throws Exception
     */
    public function testChangeMasterPasswordAbortedOnError(): void
    {
        $hash = self::$faker->sha1();

        $this->repository
            ->expects(self::once())
            ->method('transactionAware')
            ->with(self::withResolveCallableCallback());

        $request = new UpdateMasterPassRequest('123', 'a_new_master_pass', $hash);

        $this->accountMasterPasswordService
            ->expects(self::once())
            ->method('updateMasterPassword')
            ->with($request)
            ->willThrowException(ServiceException::error('5 account(s) could not be re-encrypted; rotation aborted, master password unchanged'));

        // The config hash must NOT be written when re-keying fails
        $this->configService
            ->expects(self::never())
            ->method('save');

        $this->expectException(ServiceException::class);

        $this->masterPass->changeMasterPassword($request);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdateConfig()
    {
        $hash = self::$faker->sha1();

        $this->configService
            ->expects(self::exactly(2))
            ->method('save')
            ->with(
                ...
                self::withConsecutive(['masterPwd', $hash], ['lastupdatempass', self::anything()])
            );

        $this->masterPass->updateConfig($hash);
    }

    /**
     * A demo instance refuses the rotation outright, rather than performing part of it.
     *
     * `AccountMasterPassword::processAccounts()` used to skip every account on a demo and report
     * them all as done, so that a visitor driving the flow could not re-key anybody's accounts.
     * Only that half stood still: the custom fields were re-encrypted to the new password, and
     * `updateConfig()` wrote the new hash — so the application went on believing a password that
     * opened none of the accounts, and every secret on the instance became unreadable. That is the
     * same end state as storing the hash outside the transaction, reached from the other side.
     *
     * The web has always refused before reaching this service; `sp:updateMasterPassword` had no
     * such guard, so the CLI was a live route to it.
     *
     * @throws Exception
     */
    public function testADemoInstanceRefusesTheRotation(): void
    {
        $this->config->getConfigData()->setDemoEnabled(true);

        $this->repository->expects(self::never())->method('transactionAware');
        $this->configService->expects(self::never())->method('save');
        $this->accountMasterPasswordService->expects(self::never())->method('updateMasterPassword');
        $this->accountMasterPasswordService->expects(self::never())->method('updateHistoryMasterPassword');
        $this->customFieldCryptService->expects(self::never())->method('updateMasterPassword');

        $this->expectException(ServiceException::class);
        $this->expectExceptionMessage('Ey, this is a DEMO!!');

        $this->masterPass->changeMasterPassword(new UpdateMasterPassRequest('old', 'a_new_master_pass', self::$faker->sha1()));
    }

    /**
     * Nothing is written, in particular. Before the refusal the hash and the rotation timestamp
     * were both stored while the accounts were skipped, which is precisely what made the instance
     * unopenable — so this asserts the absence directly rather than trusting the exception to
     * imply it.
     *
     * @throws Exception
     */
    public function testADemoInstanceStoresNoHashForARotationItRefused(): void
    {
        $this->config->getConfigData()->setDemoEnabled(true);

        // The transaction double has to actually run its closure, or this test passes whether or
        // not the guard is there: a `transactionAware` that never invokes what it was handed
        // reaches no `save()` either way, and the assertion below would be vacuous.
        $this->repository
            ->method('transactionAware')
            ->willReturnCallback(static fn(Closure $closure, object $newThis): mixed => $closure->call($newThis));

        $saved = [];
        $this->configService->method('save')->willReturnCallback(
            static function (string $param) use (&$saved): bool {
                $saved[] = $param;

                return true;
            }
        );

        try {
            $this->masterPass->changeMasterPassword(new UpdateMasterPassRequest('old', 'a_new_master_pass', self::$faker->sha1()));
        } catch (ServiceException) {
            // asserted above; this test is about what reached the config
        }

        self::assertSame([], $saved, 'a refused rotation must store nothing');
    }


    protected function setUp(): void
    {
        parent::setUp();

        $this->configService = $this->createMock(ConfigService::class);
        $this->accountMasterPasswordService = $this->createMock(AccountMasterPasswordService::class);
        $this->customFieldCryptService = $this->createMock(CustomFieldCryptService::class);
        $this->repository = $this->createMock(Repository::class);

        $this->masterPass = new MasterPass(
            $this->application,
            $this->configService,
            $this->accountMasterPasswordService,
            $this->customFieldCryptService,
            $this->repository
        );
    }
    /**
     * The minimum is counted in characters, as its message promises: four CJK characters are
     * twelve bytes, which a byte count let past a rule of eleven.
     */
    public function testTheMinimumLengthIsCountedInCharacters(): void
    {
        MasterPass::assertLongEnough(str_repeat('a', MasterPass::MIN_LENGTH));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Master password too short');

        MasterPass::assertLongEnough('密码很长的');
    }

    /**
     * The rotation refuses a new master password under the minimum before it touches anything —
     * `sp:updateMasterPassword` reaches it with no other check on the way.
     *
     * @throws ServiceException
     */
    public function testChangeMasterPasswordRefusesAShortPasswordBeforeReEncryptingAnything(): void
    {
        $this->accountMasterPasswordService->expects(self::never())->method('updateMasterPassword');
        $this->customFieldCryptService->expects(self::never())->method('updateMasterPassword');

        $this->expectException(InvalidArgumentException::class);

        $this->masterPass->changeMasterPassword(new UpdateMasterPassRequest('old', 'short', self::$faker->sha1()));
    }

    /**
     * Another hash of the same master password is not a change. Counting it as one asked every user
     * for a temporary password at their next sign-in.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdateHashIsNotAChange(): void
    {
        $this->configService->expects(self::once())->method('save')->with('masterPwd', 'a-hash');

        $this->masterPass->updateHash('a-hash');
    }
}
