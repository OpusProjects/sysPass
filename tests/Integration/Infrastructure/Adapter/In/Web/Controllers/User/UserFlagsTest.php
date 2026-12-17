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

namespace SP\Tests\Integration\Infrastructure\Adapter\In\Web\Controllers\User;

use SP\Domain\Core\Exceptions\SPException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\User;
use SP\Infrastructure\Database\QueryData;
use SP\Tests\Support\Generators\UserDataGenerator;
use SP\Tests\Support\IntegrationTestCase;

/**
 * Editing a user keeps the flags that the form did not offer to whoever edited it
 */
#[Group('integration')]
class UserFlagsTest extends IntegrationTestCase
{
    /** @var array<string, mixed> */
    private array $saved = [];

    /**
     * @throws SPException
     */
    protected function getUserDataDto(): UserDto
    {
        return parent::getUserDataDto()->mutate(['id' => 1, 'isAdminApp' => false]);
    }

    /**
     * The form shows a user manager neither the administrator flags nor, without mail, the password
     * change. Changing somebody's name took both away from them.
     *
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    public function theFlagsThatAreNotShownAreKept(): void
    {
        $stored = UserDataGenerator::factory()->buildUserData()->mutate(
            ['id' => 100, 'isAdminApp' => false, 'isAdminAcc' => true, 'isChangePass' => true]
        );

        $this->databaseQueryResolver = function (QueryData $queryData) use ($stored): QueryResult {
            if ($queryData->getOnErrorMessage() === 'Error while updating the user') {
                $this->saved = $queryData->getQuery()->getBindValues();
            }

            return $queryData->getMapClassName() === User::class
                ? new QueryResult([$stored])
                : new QueryResult([], 1, 100);
        };

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest(
                'post',
                'index.php',
                ['r' => 'user/saveEdit/100'],
                [
                    'name' => self::$faker->name(),
                    'login' => self::$faker->userName(),
                    'email' => self::$faker->email(),
                    'usergroup_id' => 1,
                    'userprofile_id' => 1,
                ]
            )
        );

        $this->expectOutputString('{"status":"OK","description":"User updated","data":null}');

        IntegrationTestCase::runApp($container);

        self::assertTrue($this->saved['isAdminAcc']);
        self::assertTrue($this->saved['isChangePass']);
        self::assertFalse($this->saved['isAdminApp']);
        self::assertFalse($this->saved['isDisabled'], 'one that is shown says what was sent');
    }
}
