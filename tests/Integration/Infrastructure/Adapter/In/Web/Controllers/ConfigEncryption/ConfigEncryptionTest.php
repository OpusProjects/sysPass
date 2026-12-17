<?php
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

declare(strict_types=1);

namespace SP\Tests\Integration\Infrastructure\Adapter\In\Web\Controllers\ConfigEncryption;

use SP\Domain\Common\Services\ServiceException;
use SP\Application\Crypt\Ports\TemporaryMasterPassService;
use SP\Application\Crypt\Ports\MasterPassService;
use SP\Domain\Crypt\Ports\SessionKeyService;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Application\Config\Ports\ConfigFileService;
use SP\Domain\Core\Ports\AppLockHandler;
use SP\Domain\User\Dtos\UserDto;
use SP\Tests\Support\InjectConfigParam;
use SP\Tests\Support\InjectVault;
use SP\Tests\Support\IntegrationTestCase;

/**
 * Class RefreshControllerTest
 */
#[Group('integration')]
#[InjectVault]
class ConfigEncryptionTest extends IntegrationTestCase
{
    private bool $demoEnabled = false;

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    #[InjectConfigParam(['masterPwd' => '$2y$12$cDrKi9DTKBCQyBnbJ5q8iOPLzoZMyMisR/.9cRbX2rb2oSNNEYswm'])]
    public function refresh()
    {
        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'configEncryption/refresh'])
        );

        $this->expectOutputString('{"status":"OK","description":"Master password hash updated","data":null}');

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    #[InjectConfigParam(['masterPwd' => '$2y$10$6imglyA01feP1AnEmlAgUeQPa7vysHeKQLz0MDA1Zf7iG6ep.7PaC'])]
    #[TestWith([false], 'Change accounts encryption')]
    #[TestWith([true], 'Change only hash')]
    public function save(bool $noAccountChange)
    {
        $data = [
            'current_masterpass' => 'a_password',
            'new_masterpass' => 'a_new_password',
            'new_masterpass_repeat' => 'a_new_password',
            'confirm_masterpass_change' => 'true',
            'no_account_change' => $noAccountChange,
            'isAjax' => 1
        ];

        $configData = $this->getConfigData();
        $configData['isMaintenance'] = true;

        $appLockHandler = self::createStub(AppLockHandler::class);
        $appLockHandler
            ->method('getLock')
            ->willReturn(100);

        $configData = self::createConfiguredStub(ConfigDataInterface::class, $configData);
        $configFileService = self::createStub(ConfigFileService::class);
        $configFileService
            ->method('getConfigData')
            ->willReturn($configData);

        // The session that made the change went on with the old master password: the temporary one it
        // gave next did not let anybody in, and the accounts it imported could not be opened.
        $sessionKeyService = $this->createMock(SessionKeyService::class);
        $sessionKeyService->expects($this->once())->method('saveSessionKey')->with('a_new_password');

        $definitions = [
            ConfigFileService::class => $configFileService,
            AppLockHandler::class => $appLockHandler,
            SessionKeyService::class => $sessionKeyService,
        ];

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'configEncryption/save'],
                $data
            ),
            $definitions
        );

        if ($noAccountChange) {
            $this->expectOutputString(
                '{"status":"OK","description":"Master password updated","data":["No accounts updated, only hash","Please, restart the session to update it"]}'
            );
        } else {
            $this->expectOutputString(
                '{"status":"OK","description":"Master password updated","data":"Please, restart the session to update it"}'
            );
        }

        IntegrationTestCase::runApp($container);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    public function saveTemp()
    {
        $data = [
            'temporary_masterpass_maxtime' => self::$faker->randomNumber(4),
            'temporary_masterpass_group' => self::$faker->randomNumber(3),
            'temporary_masterpass_email' => self::$faker->email()
        ];

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'configEncryption/saveTemp']),
            $data
        );

        $this->expectOutputString('{"status":"OK","description":"Temporary password generated","data":null}');

        IntegrationTestCase::runApp($container);
    }

    /**
     * A demo publishes its administrator's credentials, so the ACL in front of this stops nobody
     * and the demo check is the whole boundary. The other encryption actions refused on a demo and
     * this one did not: any visitor could overwrite the temporary master password and, with mail
     * enabled, have one emailed to every user.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    public function saveTempIsRefusedOnADemo()
    {
        $this->demoEnabled = true;

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'configEncryption/saveTemp']),
            ['temporary_masterpass_maxtime' => 3600]
        );

        $this->expectOutputString('{"status":"WARNING","description":"Ey, this is a DEMO!!","data":null}');

        IntegrationTestCase::runApp($container);
    }

    protected function getConfigData(): array
    {
        $configData = parent::getConfigData();
        $configData['isDemoEnabled'] = $this->demoEnabled;

        return $configData;
    }

    protected function getUserDataDto(): UserDto
    {
        return parent::getUserDataDto()->mutate(['id' => 100]);
    }

    /**
     * A session from before a change holds the old master password. Its hash was stored all the same,
     * and the one that opens the accounts was refused from then on.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    #[InjectConfigParam(['masterPwd' => '$2y$10$6imglyA01feP1AnEmlAgUeQPa7vysHeKQLz0MDA1Zf7iG6ep.7PaC'])]
    public function refreshIsRefusedWithAnOldMasterPassword(): void
    {
        $this->expectOutputRegex('/"status":"ERROR","description":"The current master password does not match"/');

        IntegrationTestCase::runApp(
            $this->buildContainer(
                IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'configEncryption/refresh'])
            )
        );
    }

    /**
     * A second change in the session that made the first one answered "Master password updated" and
     * changed nothing.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    public function saveDoesNotSayItChangedWhatItDidNot(): void
    {
        $masterPassService = $this->createMock(MasterPassService::class);
        $masterPassService->method('checkUserUpdateMPass')->willReturn(false);
        $masterPassService->expects($this->never())->method('changeMasterPassword');

        $this->expectOutputString(
            '{"status":"WARNING","description":"Please, restart the session for update it","data":null}'
        );

        IntegrationTestCase::runApp(
            $this->buildContainer(
                IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'configEncryption/save']),
                [MasterPassService::class => $masterPassService]
            )
        );
    }

    /**
     * One refused address fails the whole mail, though the rest are delivered. The password is there
     * all the same, and whoever made it has to know both.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     */
    #[Test]
    public function saveTempSaysWhyTheMailWasNotSent(): void
    {
        $configData = self::createConfiguredStub(
            ConfigDataInterface::class,
            ['isMailEnabled' => true] + $this->getConfigData()
        );
        $configFileService = self::createStub(ConfigFileService::class);
        $configFileService->method('getConfigData')->willReturn($configData);

        $temporaryMasterPass = self::createStub(TemporaryMasterPassService::class);
        $temporaryMasterPass->method('create')->willReturn('a-key');
        $temporaryMasterPass
            ->method('sendByEmailForAllUsers')
            ->willThrowException(ServiceException::error('Error while sending the email', 'a@example.com refused'));

        $this->expectOutputString(
            '{"status":"WARNING","description":"Temporary password generated",'
            . '"data":["Error while sending the email","a@example.com refused"]}'
        );

        IntegrationTestCase::runApp(
            $this->buildContainer(
                IntegrationTestCase::buildRequest(
                    'post',
                    'index.php',
                    ['r' => 'configEncryption/saveTemp'],
                    ['temporary_masterpass_email' => 'on']
                ),
                [
                    ConfigFileService::class => $configFileService,
                    TemporaryMasterPassService::class => $temporaryMasterPass,
                ]
            )
        );
    }
}
