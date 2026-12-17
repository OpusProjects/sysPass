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

namespace SP\Tests\Unit\Infrastructure\Adapter\Out\Account\Repositories;

use SP\Infrastructure\Database\MysqlQueryFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Core\Exceptions\ContextException;
use SP\Domain\Common\Models\Item;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Infrastructure\Adapter\Out\Account\Repositories\AccountToTag;
use SP\Infrastructure\Database\QueryData;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class AccountToTagRepositoryTest
 *
 */
#[Group('unitary')]
class AccountToTagTest extends UnitaryTestCase
{
    private MockObject|DatabaseInterface $database;
    private AccountToTag $accountToTag;

    public function testGetTagsByAccountId(): void
    {
        $id = self::$faker->randomNumber();

        $callback = new Callback(
            static function (QueryData $arg) use ($id) {
                $query = $arg->getQuery();

                return $query->getBindValues()['accountId'] === $id
                       && $arg->getMapClassName() === Item::class
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback)
            ->willReturn(new QueryResult());

        $this->accountToTag->getTagsByAccountId($id);
    }

    public function testGetTagsByAccountIds(): void
    {
        $ids = [self::$faker->randomNumber(), self::$faker->randomNumber()];

        $callback = new Callback(
            static function (QueryData $arg) use ($ids) {
                $query = $arg->getQuery();

                // Aura expands an array binding into one numbered placeholder per value.
                // Rows carry the joined accountId, which only Simple accepts: models reject
                // dynamic properties, so mapping these to Item would fail at hydration.
                return array_values($query->getBindValues()) === $ids
                       && $arg->getMapClassName() === Simple::class
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback)
            ->willReturn(new QueryResult());

        $this->accountToTag->getTagsByAccountIds($ids);
    }

    /**
     * No accounts means nothing to look up — and an empty IN () list is not valid SQL.
     */
    public function testGetTagsByAccountIdsWithNoIdsSkipsTheQuery(): void
    {
        $this->database
            ->expects(self::never())
            ->method('runQuery');

        self::assertSame(0, $this->accountToTag->getTagsByAccountIds([])->getNumRows());
    }

    /**
     * An account can have any number of tags (or none), so any affected row count (including
     * zero, or more than one) is a successful outcome, not just exactly one.
     *
     * @throws QueryException
     * @throws ConstraintException
     */
    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([2])]
    public function testDeleteByAccountId(int $affectedRows): void
    {
        $accountId = self::$faker->randomNumber();

        $callback = new Callback(
            static function (QueryData $arg) use ($accountId) {
                $query = $arg->getQuery();
                $params = $query->getBindValues();

                return $params['accountId'] === $accountId
                       && !empty($query->getStatement());
            }
        );

        $this->database
            ->expects(self::once())
            ->method('runQuery')
            ->with($callback)
            ->willReturn(new QueryResult(null, $affectedRows));

        $this->accountToTag->deleteByAccountId($accountId);
    }

    /**
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testAdd(): void
    {
        $id = self::$faker->randomNumber();
        $tags = self::getRandomNumbers(10);

        $callbacks = array_map(
            static function ($tag) use ($id) {
                return [
                    new Callback(
                        static function (QueryData $arg) use ($id, $tag) {
                            $query = $arg->getQuery();
                            $params = $query->getBindValues();

                            return $params['accountId'] === $id
                                   && $params['tagId'] === $tag
                                   && !empty($query->getStatement());
                        }
                    ),
                ];
            },
            $tags
        );

        $this->database
            ->expects(self::exactly(count($tags)))
            ->method('runQuery')
            ->with(...self::withConsecutive(...$callbacks));

        $this->accountToTag->add($id, $tags);
    }

    /**
     * @throws ContextException
     * @throws Exception
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->database = $this->createMock(DatabaseInterface::class);
        $queryFactory = new MysqlQueryFactory();

        $this->accountToTag = new AccountToTag(
            $this->database,
            $this->context,
            $this->application->getEventDispatcher(),
            $queryFactory,
        );
    }

    /**
     * An API request that repeated a tag was refused with a database error.
     *
     * @throws ConstraintException
     * @throws QueryException
     */
    public function testAddWritesARepeatedTagOnce(): void
    {
        $this->database->expects(self::exactly(2))->method('runQuery');

        $this->accountToTag->add(1, [3, 5, 3]);
    }
}
