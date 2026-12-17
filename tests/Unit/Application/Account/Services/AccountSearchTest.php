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

use SP\Domain\Core\Exceptions\NoSuchItemException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\InvocationStubber;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SP\Domain\Account\Dtos\AccountSearchFilterDto;
use SP\Domain\Account\Ports\AccountSearchConstants;
use SP\Domain\Account\Ports\AccountSearchRepository;
use SP\Application\Account\Services\AccountSearch;
use SP\Domain\User\Models\User;
use SP\Domain\User\Models\UserGroup;
use SP\Application\User\Ports\UserGroupService;
use SP\Application\User\Ports\UserService;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Tests\Unit\Domain\Account\Services\Builders\AccountSearchTokenizerDataTrait;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class AccountSearchTest
 *
 */
#[Group('unitary')]
class AccountSearchTest extends UnitaryTestCase
{
    use AccountSearchTokenizerDataTrait;

    private AccountSearchRepository|MockObject $accountSearchRepository;
    private AccountSearch                      $accountSearch;

    /**
     * @param string $search
     * @param string $expectedString
     */
    #[DataProvider('searchUsingStringDataProvider')]
    public function testGetByFilter(string $search, string $expectedString)
    {
        $accountSearchFilter = AccountSearchFilterDto::build($search);
        $queryResult = new QueryResult();

        $this->accountSearchRepository
            ->expects(self::once())
            ->method('getByFilter')
            ->with($accountSearchFilter)
            ->willReturn($queryResult);

        $out = $this->accountSearch->getByFilter($accountSearchFilter);

        $this->assertSame($queryResult, $out);
    }

    /**
     * An empty search text skips the tokenizer entirely: no advanced filter, no condition and no
     * text-search value is ever set on the repository, which is handed the filter dto as-is.
     */
    public function testGetByFilterWithoutASearchTextSkipsAllFiltering()
    {
        $accountSearchFilter = AccountSearchFilterDto::build('');
        $queryResult = new QueryResult();

        $this->accountSearchRepository
            ->expects(self::once())
            ->method('getByFilter')
            ->with($accountSearchFilter)
            ->willReturn($queryResult);

        $this->accountSearchRepository->expects(self::never())->method('withFilterForUser');
        $this->accountSearchRepository->expects(self::never())->method('withFilterForOwner');
        $this->accountSearchRepository->expects(self::never())->method('withFilterForGroup');
        $this->accountSearchRepository->expects(self::never())->method('withFilterForIsExpired');
        $this->accountSearchRepository->expects(self::never())->method('withFilterForIsPrivate');

        $out = $this->accountSearch->getByFilter($accountSearchFilter);

        $this->assertSame($queryResult, $out);
        // Never tokenized, so the "clean" search text used for the free-text WHERE clause was
        // never set either.
        $this->assertNull($accountSearchFilter->getCleanTxtSearch());
    }

    /**
     * "0" is a search term like any other — an account named after a version, a host ending in a
     * zero, a note mentioning one. It used to be dropped before the tokenizer ran, because PHP
     * reads the string "0" as empty, and the request then carried no text filter at all: the user
     * asking for 0 got the entire unfiltered list back instead of the matches.
     */
    public function testGetByFilterKeepsASearchForZero()
    {
        $accountSearchFilter = AccountSearchFilterDto::build('0');

        $this->accountSearchRepository
            ->expects(self::once())
            ->method('getByFilter')
            ->with($accountSearchFilter)
            ->willReturn(new QueryResult());

        $this->accountSearch->getByFilter($accountSearchFilter);

        self::assertSame('0', $accountSearchFilter->getCleanTxtSearch());
    }

    /**
     * @param string $search
     * @param array $expected
     */
    #[DataProvider('searchByItemDataProvider')]
    public function testGetByFilterUsingItems(string $search, array $expected)
    {
        $accountSearchFilter = AccountSearchFilterDto::build($search);
        $queryResult = new QueryResult();

        $this->accountSearchRepository
            ->expects(self::once())
            ->method('getByFilter')
            ->with($accountSearchFilter)
            ->willReturn($queryResult);

        $this->buildExpectationForFilter(array_keys($expected)[0]);

        $this->accountSearch->getByFilter($accountSearchFilter);
    }

    /**
     * The operator can come as a parameter, and a text that names none leaves it alone.
     */
    public function testGetByFilterKeepsTheOperatorItWasGiven(): void
    {
        $accountSearchFilter = AccountSearchFilterDto::build('some text');
        $accountSearchFilter->setFilterOperator(AccountSearchConstants::FILTER_CHAIN_OR);

        $this->accountSearch->getByFilter($accountSearchFilter);

        self::assertSame(AccountSearchConstants::FILTER_CHAIN_OR, $accountSearchFilter->getFilterOperator());

        $accountSearchFilter = AccountSearchFilterDto::build('some text op:and');
        $accountSearchFilter->setFilterOperator(AccountSearchConstants::FILTER_CHAIN_OR);

        $this->accountSearch->getByFilter($accountSearchFilter);

        self::assertSame(AccountSearchConstants::FILTER_CHAIN_AND, $accountSearchFilter->getFilterOperator());
    }

    private function buildExpectationForFilter(string $filter): InvocationStubber
    {
        switch ($filter) {
            case AccountSearchConstants::FILTER_USER_NAME:
                return $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForUser');
            case AccountSearchConstants::FILTER_OWNER:
                return $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForOwner');
            case AccountSearchConstants::FILTER_GROUP_NAME:
                return $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForGroup');
            case AccountSearchConstants::FILTER_MAIN_GROUP:
                return $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForMainGroup');
            case AccountSearchConstants::FILTER_FILE_NAME:
                return $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForFile');
            case AccountSearchConstants::FILTER_ACCOUNT_ID:
                return $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForAccountId');
            case AccountSearchConstants::FILTER_CLIENT_NAME:
                return $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForClient');
            case AccountSearchConstants::FILTER_CATEGORY_NAME:
                return $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForCategory');
            case AccountSearchConstants::FILTER_ACCOUNT_NAME_REGEX:
                return $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForAccountNameRegex');
        }

        throw new RuntimeException('Invalid filter');
    }

    /**
     * A search for a user or a group that does not exist finds nothing. Skipping the filter
     * answered with every account the caller can read.
     */
    public function testGetByFilterForAnUnknownUserOrGroupMatchesNothing(): void
    {
        $userService = $this->createStub(UserService::class);
        $userService->method('getByLogin')->willThrowException(NoSuchItemException::error('User not found'));
        $userGroupService = $this->createStub(UserGroupService::class);
        $userGroupService->method('getByName')->willThrowException(NoSuchItemException::info('Group not found'));

        $this->accountSearchRepository->expects(self::once())->method('withFilterForUser')->with(0, 0);
        $this->accountSearchRepository->expects(self::once())->method('withFilterForGroup')->with(0);

        (new AccountSearch($this->application, $userService, $userGroupService, $this->accountSearchRepository))
            ->getByFilter(AccountSearchFilterDto::build('user:nobody group:nothing'));
    }

    /**
     * @param string $search
     * @param array $expected
     */
    #[DataProvider('searchByItemDataProvider')]
    public function testGetByFilterUsingItemsDoesNotThrowException(string $search, array $expected)
    {
        $accountSearchFilter = AccountSearchFilterDto::build($search);
        $queryResult = new QueryResult();

        $this->accountSearchRepository
            ->expects(self::once())
            ->method('getByFilter')
            ->with($accountSearchFilter)
            ->willReturn($queryResult);

        $mock = $this->buildExpectationForFilter(array_keys($expected)[0]);
        $mock->willThrowException(new RuntimeException('test'));

        $this->accountSearch->getByFilter($accountSearchFilter);
    }

    /**
     * @param string $search
     * @param array $expected
     */
    #[DataProvider('searchByConditionDataProvider')]
    public function testGetByFilterUsingConditions(string $search, array $expected)
    {
        $accountSearchFilter = AccountSearchFilterDto::build($search);
        $queryResult = new QueryResult();

        $this->accountSearchRepository
            ->expects(self::once())
            ->method('getByFilter')
            ->with($accountSearchFilter)
            ->willReturn($queryResult);

        $this->buildExpectationForCondition($expected[0]);

        $this->accountSearch->getByFilter($accountSearchFilter);
    }

    private function buildExpectationForCondition(string $condition): void
    {
        switch ($condition) {
            case AccountSearchConstants::FILTER_IS_EXPIRED:
                $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForIsExpired');
                break;
            case AccountSearchConstants::FILTER_NOT_EXPIRED:
                $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForIsNotExpired');
                break;
            case AccountSearchConstants::FILTER_IS_PRIVATE:
                $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForIsPrivate')
                    ->with($this->context->getUserData()->id, $this->context->getUserData()->userGroupId);
                break;
            case AccountSearchConstants::FILTER_NOT_PRIVATE:
                $this->accountSearchRepository
                    ->expects(self::once())
                    ->method('withFilterForIsNotPrivate');
                break;
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $userService = $this->createStub(UserService::class);
        $userService
            ->method('getByLogin')
            ->willReturn(
                new User([
                             'id' => self::$faker->randomNumber(),
                             'userGroupId' => self::$faker->randomNumber(),
                         ])
            );

        $userGroupService = $this->createStub(UserGroupService::class);
        $userGroupService
            ->method('getByName')
            ->willReturn(
                new UserGroup([
                                  'id' => self::$faker->randomNumber(),
                              ])
            );

        $this->accountSearchRepository = $this->createMock(AccountSearchRepository::class);

        $this->accountSearch = new AccountSearch(
            $this->application,
            $userService,
            $userGroupService,
            $this->accountSearchRepository
        );
    }
}
