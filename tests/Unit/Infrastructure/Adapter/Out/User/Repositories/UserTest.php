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

namespace SP\Tests\Unit\Infrastructure\Adapter\Out\User\Repositories;

use SP\Domain\User\Models\UserList;
use SP\Infrastructure\Database\MysqlQueryFactory;
use Aura\SqlQuery\Common\DeleteInterface;
use Aura\SqlQuery\Common\InsertInterface;
use Aura\SqlQuery\Common\SelectInterface;
use Aura\SqlQuery\Common\UpdateInterface;
use JsonException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Common\Models\Simple as SimpleModel;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\User as UserModel;
use SP\Domain\User\Models\UserList as UserListModel;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Infrastructure\Adapter\Out\User\Repositories\User;
use SP\Tests\Support\Generators\UserDataGenerator;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class UserTest
 */
#[Group('unitary')]
class UserTest extends UnitaryTestCase
{

    private User                         $user;
    private MockObject|DatabaseInterface $database;

    /**
     * Every placeholder is the user being asked about.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testGetUsageForUser()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 8
                           && count(array_unique($params)) === 1
                           && array_values($params)[0] === 100;
                })
            );

        $this->user->getUsageForUser(100);
    }

    /**
     * The query covers every relation that stops a user being deleted.
     *
     * Counting bind values does not: the previous version of the test above passed while the
     * account history and the notifications — two of the six `RESTRICT` foreign keys onto `User` —
     * were absent from the query entirely, so the view could report nothing blocking a delete that
     * the database then refused.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testGetUsageForUserCoversEveryRelationThatBlocksADelete()
    {
        $statement = null;

        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) use (&$statement) {
                    $statement = $queryData->getQuery()->getStatement();

                    return true;
                })
            );

        $this->user->getUsageForUser(100);

        foreach (['Account', 'AccountHistory', 'Notification', 'PublicLink'] as $table) {
            self::assertStringContainsString(
                sprintf('`%s`', $table),
                (string)$statement,
                sprintf('%s references User without ON DELETE, so it blocks a delete and must be reported', $table)
            );
        }
    }

    /**
     * @throws SPException
     */
    public function testCreate()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $callbackDuplicate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 3
                       && $params['login'] === $user->getLogin()
                       && $params['email'] === $user->getEmail()
                       && $params['ssoLogin'] === $user->getSsoLogin()
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $callbackCreate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 22
                       && count(array_diff_assoc($params, $user->toArray(null, ['id', 'hashSalt']))) === 0
                       && is_a($query, InsertInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::exactly(2))
            ->method('runQuery')
            ->with(...self::withConsecutive([$callbackDuplicate], [$callbackCreate]))
            ->willReturn(new QueryResult([]), new QueryResult([1]));

        $this->user->create($user);
    }

    /**
     * @throws SPException
     */
    public function testCreateWithDuplicate()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $callbackDuplicate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 3
                       && $params['login'] === $user->getLogin()
                       && $params['email'] === $user->getEmail()
                       && $params['ssoLogin'] === $user->getSsoLogin()
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackDuplicate)
            ->willReturn(new QueryResult([1]));

        $this->expectException(DuplicatedItemException::class);
        $this->expectExceptionMessage('Duplicated user login/email');

        $this->user->create($user);
    }

    public function testGetUserEmail()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 0
                           && $queryData->getMapClassName() === UserModel::class;
                })
            );

        $this->user->getUserEmail();
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdateOnLogin()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $callbackUpdate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                $expected = $user->toArray(['pass', 'name', 'email', 'isLdap', 'login']);
                $expected['ssoLogin'] = $user->getLogin();
                $count = count(array_diff_assoc($params, $expected));

                return count($params) === 6
                       && $count === 0
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        $out = $this->user->updateOnLogin($user);

        $this->assertEquals(1, $out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdateMasterPassById()
    {
        $callbackUpdate = new Callback(
            static function (QueryData $arg) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 3
                       && $params['mPass'] === 'super_secret'
                       && $params['mKey'] === 'a_key'
                       && $params['id'] === 100
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        $out = $this->user->updateMasterPassById(100, 'super_secret', 'a_key');

        $this->assertEquals(1, $out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testDelete()
    {
        $id = self::$faker->randomNumber();

        $callback = new Callback(
            static function (QueryData $arg) use ($id) {
                $query = $arg->getQuery();

                return $query->getBindValues()['id'] === $id
                       && is_a($query, DeleteInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database->expects(self::once())->method('runQuery')->with($callback);

        $this->user->delete($id);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testGetById()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 1
                           && $params['id'] === 100
                           && $queryData->getMapClassName() === UserModel::class;
                })
            );

        $this->user->getById(100);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testDeleteByIdBatch()
    {
        $ids = [self::$faker->randomNumber(), self::$faker->randomNumber(), self::$faker->randomNumber()];

        $callback = new Callback(
            static function (QueryData $arg) use ($ids) {
                $query = $arg->getQuery();
                $values = $query->getBindValues();

                return count($values) === 3
                       && array_shift($values) === array_shift($ids)
                       && array_shift($values) === array_shift($ids)
                       && array_shift($values) === array_shift($ids)
                       && $arg->getMapClassName() === SimpleModel::class
                       && is_a($query, DeleteInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback);

        $this->user->deleteByIdBatch($ids);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testDeleteByIdBatchWithNoIds(): void
    {
        $this->database
            ->expects(self::never())
            ->method('runQuery');

        $this->user->deleteByIdBatch([]);
    }

    public function testGetAll()
    {
        $callback = new Callback(
            static function (QueryData $arg) {
                $query = $arg->getQuery();
                return $arg->getMapClassName() === UserModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback);

        $this->user->getAll();
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdateLastLoginById()
    {
        $callbackUpdate = new Callback(
            static function (QueryData $arg) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 1
                       && $params['id'] === 100
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        $out = $this->user->updateLastLoginById(100);

        $this->assertEquals(1, $out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testGetByLogin()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 2
                           && $params['login'] === 'a_login'
                           && $params['ssoLogin'] === 'a_login'
                           // The bar on top of every page shows the name of the group
                           && str_contains($queryData->getQuery()->getStatement(), 'userGroupName')
                           && $queryData->getMapClassName() === UserList::class;
                })
            );

        $this->user->getByLogin('a_login');
    }

    /**
     * @throws DuplicatedItemException
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdate()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $callbackDuplicate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 4
                       && $params['id'] === $user->getId()
                       && $params['login'] === $user->getLogin()
                       && $params['email'] === $user->getEmail()
                       && $params['ssoLogin'] === $user->getSsoLogin()
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $callbackUpdate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 22
                       && count(array_diff_assoc($params, $user->toArray(null, ['hashSalt', 'lastUpdate']))) === 0
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::exactly(2))
            ->method('runQuery')
            ->with(...self::withConsecutive([$callbackDuplicate], [$callbackUpdate]))
            ->willReturn(new QueryResult([]), new QueryResult([1]));

        $this->user->update($user);
    }

    /**
     * @throws SPException
     */
    public function testUpdateWithDuplicate()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $callbackDuplicate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 4
                       && $params['id'] === $user->getId()
                       && $params['login'] === $user->getLogin()
                       && $params['email'] === $user->getEmail()
                       && $params['ssoLogin'] === $user->getSsoLogin()
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackDuplicate)
            ->willReturn(new QueryResult([1]));

        $this->expectException(DuplicatedItemException::class);
        $this->expectExceptionMessage('Duplicated user login/email');

        $this->user->update($user);
    }

    public function testGetUserEmailById()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 2
                           && array_shift($params) === 100
                           && array_shift($params) === 200
                           && $queryData->getMapClassName() === UserModel::class;
                })
            );

        $this->user->getUserEmailById([100, 200]);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testGetUserEmailByIdWithNoIds(): void
    {
        $this->database
            ->expects(self::never())
            ->method('runQuery');

        $this->user->getUserEmailById([]);
    }

    public function testCheckExistsByLogin()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 2
                           && $params['login'] === 'a_login'
                           && $params['ssoLogin'] === 'a_login'
                           && $queryData->getMapClassName() === SimpleModel::class;
                })
            )
            ->willReturn(new QueryResult([1]));

        $out = $this->user->checkExistsByLogin('a_login');

        $this->assertTrue($out);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testGetUserEmailForGroup()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return count($params) === 2
                           && $params['userGroupId'] === 100
                           && $params['userGroupId2'] === 100
                           && $queryData->getMapClassName() === UserModel::class;
                })
            );

        $this->user->getUserEmailForGroup(100);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testSearch()
    {
        $item = new ItemSearchDto(self::$faker->name());

        $callback = new Callback(
            static function (QueryData $arg) use ($item) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();
                $searchStringLike = '%' . $item->getSearchString() . '%';

                return count($params) === 2
                       && $params['name'] === $searchStringLike
                       && $params['login'] === $searchStringLike
                       && $arg->getMapClassName() === UserListModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback, true);

        $this->user->search($item);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testSearchWithNoString()
    {
        $item = new ItemSearchDto();

        $callback = new Callback(
            static function (QueryData $arg) use ($item) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 0
                       && $arg->getMapClassName() === UserListModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback, true);

        $this->user->search($item);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     */
    public function testSearchWithAdmin()
    {
        $this->context->setUserData(
            UserDto::fromModel(
                UserDataGenerator::factory()
                                 ->buildUserData()
                                 ->mutate(
                                     [
                                         'isAdminApp' => true,
                                     ]
                                 )
            )
        );

        $item = new ItemSearchDto(self::$faker->name());

        $callback = new Callback(
            static function (QueryData $arg) use ($item) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();
                $searchStringLike = '%' . $item->getSearchString() . '%';

                return count($params) === 2
                       && $params['name'] === $searchStringLike
                       && $params['login'] === $searchStringLike
                       && $arg->getMapClassName() === UserListModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback, true);

        $this->user->search($item);
    }

    /**
     * @throws ConstraintException
     * @throws JsonException
     * @throws QueryException
     */
    public function testUpdatePreferencesById()
    {
        $userPreferences = UserDataGenerator::factory()->buildUserPreferencesData();

        $callbackUpdate = new Callback(
            static function (QueryData $arg) use ($userPreferences) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 2
                       && $params['id'] === 100
                       && $params['preferences'] === $userPreferences->toJson()
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        $this->user->updatePreferencesById(100, $userPreferences);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdatePassById()
    {
        $user = UserDataGenerator::factory()->buildUserData();

        $callbackUpdate = new Callback(
            static function (QueryData $arg) use ($user) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 5
                       && $params['id'] === $user->getId()
                       && $params['pass'] === $user->getPass()
                       && $params['isChangePass'] === $user->isChangePass()
                       && $params['isChangedPass'] === $user->isChangedPass()
                       && $params['isMigrate'] === $user->isMigrate()
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        $this->user->updatePassById($user);
    }

    /**
     * A re-hash at sign-in writes the hash and nothing else: the same password must not be marked
     * as changed, which would ask for the previous one to re-key the master password.
     */
    public function testUpdatePassHashByIdWritesOnlyTheHash()
    {
        $callbackUpdate = new Callback(
            static function (QueryData $arg) {
                $query = $arg->getQuery();

                return $query->getBindValues() === ['pass' => 'a-new-hash', 'id' => 7]
                       && is_a($query, UpdateInterface::class)
                       && !str_contains($query->getStatement(), 'isChangedPass');
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callbackUpdate)
            ->willReturn(new QueryResult(null, 1));

        self::assertSame(1, $this->user->updatePassHashById(7, 'a-new-hash'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = $this->createMock(DatabaseInterface::class);
        $queryFactory = new MysqlQueryFactory();

        $this->user = new User(
            $this->database,
            $this->context,
            $this->application->getEventDispatcher(),
            $queryFactory,
        );
    }

    /**
     * A directory with no address for the user says nothing about the one that was set here.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdateOnLoginKeepsWhatTheDirectoryDoesNotTell()
    {
        $this->database
            ->expects($this->once())
            ->method('runQuery')
            ->with(
                self::callback(static function (QueryData $queryData) {
                    $params = $queryData->getQuery()->getBindValues();

                    return !array_key_exists('email', $params)
                           && !array_key_exists('name', $params)
                           && $params['login'] === 'a_login';
                })
            );

        $this->user->updateOnLogin(new UserModel(['login' => 'a_login', 'pass' => 'a_hash', 'name' => '']));
    }
}
