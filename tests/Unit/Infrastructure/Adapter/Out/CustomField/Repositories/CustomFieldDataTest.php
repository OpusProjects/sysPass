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

namespace SP\Tests\Unit\Infrastructure\Adapter\Out\CustomField\Repositories;

use SP\Infrastructure\Database\MysqlQueryFactory;
use Aura\SqlQuery\Common\DeleteInterface;
use Aura\SqlQuery\Common\InsertInterface;
use Aura\SqlQuery\Common\SelectInterface;
use Aura\SqlQuery\Common\UpdateInterface;
use Exception;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Constraint\Callback;
use SP\Domain\Common\Models\Simple as SimpleModel;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\CustomField\Models\CustomFieldData as CustomFieldDataModel;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Infrastructure\Adapter\Out\CustomField\Repositories\CustomFieldData;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Tests\Support\Generators\CustomFieldDataGenerator;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class CustomFieldDataTest
 *
 */
#[Group('unitary')]
class CustomFieldDataTest extends UnitaryTestCase
{
    private DatabaseInterface|MockObject $database;


    private CustomFieldData $customFieldData;

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testDeleteBatch()
    {
        $itemIds = [self::$faker->randomNumber(), self::$faker->randomNumber(), self::$faker->randomNumber()];
        $moduleId = self::$faker->randomNumber();

        $callback = new Callback(
            static function (QueryData $arg) use ($itemIds, $moduleId) {
                $query = $arg->getQuery();
                $bindValues = $query->getBindValues();

                return count($bindValues) === 2
                       && $bindValues['itemIds'] === $itemIds
                       && $bindValues['moduleId'] === $moduleId
                       && is_a($query, DeleteInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback);

        $this->customFieldData->deleteBatch($itemIds, $moduleId);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testDeleteBatchWithNoItems()
    {
        $moduleId = self::$faker->randomNumber();

        $this->database
            ->expects(self::never())
            ->method('runQuery');

        $result = $this->customFieldData->deleteBatch([], $moduleId);

        $this->assertEquals(0, $result->getNumRows());
    }

    /**
     * The delete that clears one field carries the definition as well as the item and the module.
     *
     * deleteBatch() above is keyed on the item and the module only — right for deleting the item,
     * wrong for clearing one of its fields, which used to take every other field with it. The
     * assertion is on the emitted statement's bound values rather than on a row count, because a
     * WHERE clause that is missing a condition still deletes successfully.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testDeleteForDefinitionIsKeyedOnTheDefinitionToo()
    {
        $itemId = self::$faker->numberBetween(1, 1000);
        $moduleId = self::$faker->numberBetween(1, 1000);
        $definitionId = self::$faker->numberBetween(1, 1000);

        $callback = new Callback(
            static function (QueryData $arg) use ($itemId, $moduleId, $definitionId) {
                $query = $arg->getQuery();
                $bindValues = $query->getBindValues();

                return count($bindValues) === 3
                       && $bindValues['moduleId'] === $moduleId
                       && $bindValues['itemId'] === $itemId
                       && $bindValues['definitionId'] === $definitionId
                       && is_a($query, DeleteInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback);

        $this->customFieldData->deleteForDefinition($itemId, $moduleId, $definitionId);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testCheckExists()
    {
        $itemId = self::$faker->randomNumber();
        $moduleId = self::$faker->randomNumber();
        $definitionId = self::$faker->randomNumber();

        $callback = new Callback(
            static function (QueryData $arg) use ($itemId, $moduleId, $definitionId) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 3
                       && $params['moduleId'] === $moduleId
                       && $params['itemId'] === $itemId
                       && $params['definitionId'] === $definitionId
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback)
            ->willReturn(new QueryResult([1]));

        self::assertTrue($this->customFieldData->checkExists($itemId, $moduleId, $definitionId));
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testCheckExistsWithNoResults()
    {
        $itemId = self::$faker->randomNumber();
        $moduleId = self::$faker->randomNumber();
        $definitionId = self::$faker->randomNumber();

        $callback = new Callback(
            static function (QueryData $arg) use ($itemId, $moduleId, $definitionId) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 3
                       && $params['moduleId'] === $moduleId
                       && $params['itemId'] === $itemId
                       && $params['definitionId'] === $definitionId
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback)
            ->willReturn(new QueryResult([]));

        self::assertFalse($this->customFieldData->checkExists($itemId, $moduleId, $definitionId));
    }

    public function testGetAll()
    {
        $callback = new Callback(
            static function (QueryData $arg) {
                $query = $arg->getQuery();
                return $arg->getMapClassName() === CustomFieldDataModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback);

        $this->customFieldData->getAll();
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testCreate()
    {
        $customFieldData = CustomFieldDataGenerator::factory()->buildCustomFieldData(true);

        $callback = new Callback(
            static function (QueryData $arg) use ($customFieldData) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 5
                       && $params['itemId'] === $customFieldData->getItemId()
                       && $params['moduleId'] === $customFieldData->getModuleId()
                       && $params['definitionId'] === $customFieldData->getDefinitionId()
                       && $params['data'] === $customFieldData->getData()
                       && $params['key'] === $customFieldData->getKey()
                       && is_a($query, InsertInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback)
            ->willReturn(new QueryResult([]));

        $this->customFieldData->create($customFieldData);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testUpdate()
    {
        $customFieldData = CustomFieldDataGenerator::factory()->buildCustomFieldData(true);

        $callback = new Callback(
            static function (QueryData $arg) use ($customFieldData) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return count($params) === 5
                       && $params['itemId'] === $customFieldData->getItemId()
                       && $params['moduleId'] === $customFieldData->getModuleId()
                       && $params['definitionId'] === $customFieldData->getDefinitionId()
                       && $params['data'] === $customFieldData->getData()
                       && $params['key'] === $customFieldData->getKey()
                       && is_a($query, UpdateInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback)
            ->willReturn(new QueryResult([]));

        $this->customFieldData->update($customFieldData);
    }

    /**
     * @throws Exception
     */
    public function testGetForModuleAndItemId()
    {
        $itemId = self::$faker->randomNumber();
        $moduleId = self::$faker->randomNumber();

        $callback = new Callback(
            static function (QueryData $arg) use ($moduleId, $itemId) {
                $query = $arg->getQuery();
                $values = $query->getBindValues();
                $statement = $query->getStatement();

                return $values['moduleId'] === $moduleId
                       && $values['itemId'] === $itemId
                       && $arg->getMapClassName() === SimpleModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($statement)
                       && str_contains($statement, '`CF_Definition`.`id` AS `definitionId`')
                       && str_contains($statement, '`CF_Definition`.`name` AS `definitionName`')
                       && str_contains($statement, '`CF_Definition`.`moduleId`')
                       && str_contains($statement, '`CF_Definition`.`required`')
                       && str_contains($statement, '`CF_Definition`.`help`')
                       && str_contains($statement, '`CF_Definition`.`showInList`')
                       && str_contains($statement, '`CF_Definition`.`isEncrypted`')
                       && str_contains($statement, '`CF_Data`.`data`')
                       && str_contains($statement, '`CF_Data`.`key`')
                       && str_contains($statement, '`CF_Type`.`id` AS `typeId`')
                       && str_contains($statement, '`CF_Type`.`name` AS `typeName`')
                       && str_contains($statement, '`CF_Type`.`text` AS `typeText`');
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback);

        $this->customFieldData->getForModuleAndItemId($moduleId, $itemId);
    }

    public function testGetAllEncrypted()
    {
        $callback = new Callback(
            static function (QueryData $arg) {
                $query = $arg->getQuery();
                return $arg->getMapClassName() === CustomFieldDataModel::class
                       && is_a($query, SelectInterface::class)
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback);

        $this->customFieldData->getAllEncrypted();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->database = $this->createMock(DatabaseInterface::class);
        $queryFactory = new MysqlQueryFactory();

        $this->customFieldData = new CustomFieldData(
            $this->database,
            $this->context,
            $this->application->getEventDispatcher(),
            $queryFactory,
        );
    }
}
