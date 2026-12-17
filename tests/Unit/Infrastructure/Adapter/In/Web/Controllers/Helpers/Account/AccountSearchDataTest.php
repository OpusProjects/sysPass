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

namespace SP\Tests\Unit\Infrastructure\Adapter\In\Web\Controllers\Helpers\Account;

use SP\Domain\Account\Models\AccountPermissionItem;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvokedCount;
use SP\Domain\Account\Dtos\AccountAclDto;
use SP\Domain\Account\Dtos\AccountCacheDto;
use SP\Application\Account\Ports\AccountAclService;
use SP\Application\Account\Ports\AccountCacheService;
use SP\Application\Account\Ports\AccountToFavoriteService;
use SP\Domain\Account\Ports\AccountToTagRepository;
use SP\Domain\Account\Models\AccountSearchView;
use SP\Domain\Common\Models\Item;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Storage\Ports\FileCacheService;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Domain\Core\Exceptions\FileException;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\Account\AccountSearchData;
use SP\Tests\Support\Generators\AccountDataGenerator;
use SP\Tests\Support\UnitaryTestCase;

use function PHPUnit\Framework\exactly;
use function PHPUnit\Framework\once;

/**
 * Class AccountSearchDataTest
 *
 */
#[Group('unitary')]
#[AllowMockObjectsWithoutExpectations]
class AccountSearchDataTest extends UnitaryTestCase
{

    private AccountSearchData                   $accountSearchDataBuilder;
    private AccountAclService|MockObject        $accountAclService;
    private AccountCacheService|MockObject      $accountCacheService;
    private AccountToTagRepository|MockObject   $accountToTagRepository;
    private AccountToFavoriteService|MockObject $accountToFavoriteService;
    private MockObject|FileCacheService         $fileCache;

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws SPException
     */
    public function testBuildFrom(): void
    {
        $accountSearchView =
            array_map(static fn() => AccountDataGenerator::factory()->buildAccountSearchView(), range(0, 4));
        $numResults = count($accountSearchView);

        $queryResult = new QueryResult($accountSearchView);

        $this->accountToFavoriteService
            ->expects(once())
            ->method('getForUserId')
            ->with($this->context->getUserData()->id);

        $this->accountCacheService
            ->expects(exactly($numResults))
            ->method('getCacheForAccount')
            ->willReturn(new AccountCacheDto(100, [new AccountPermissionItem(['id' => 200])], [new AccountPermissionItem(['id' => 300])]));

        $invokedCount = new InvokedCount($numResults);
        $this->accountAclService
            ->expects($invokedCount)
            ->method('getAcl')
            ->with(
                AclActionsInterface::ACCOUNT_SEARCH,
                self::callback(static function (AccountAclDto $current) use ($accountSearchView, $invokedCount) {
                    return $current->getAccountId() ===
                           $accountSearchView[$invokedCount->numberOfInvocations() - 1]->getId()
                           && $current->getUsersId() == [new AccountPermissionItem(['id' => 200])]
                           && $current->getUserGroupsId() == [new AccountPermissionItem(['id' => 300])];
                })
            );

        // One query for the whole page, not one per result.
        $this->accountToTagRepository
            ->expects(once())
            ->method('getTagsByAccountIds')
            ->with(array_map(static fn(AccountSearchView $a) => $a->getId(), $accountSearchView))
            ->willReturn(new QueryResult([]));

        $this->fileCache
            ->expects(exactly($numResults))
            ->method('save');

        $this->accountSearchDataBuilder->buildFrom($queryResult);
    }

    /**
     * The page's tags come back in a single query, so they have to be handed to the account they
     * actually belong to.
     *
     * @throws QueryException
     * @throws ConstraintException
     * @throws SPException
     */
    public function testBuildFromGroupsTagsByAccount(): void
    {
        $first = AccountDataGenerator::factory()->buildAccountSearchView()->mutate(['id' => 1]);
        $second = AccountDataGenerator::factory()->buildAccountSearchView()->mutate(['id' => 2]);

        $this->accountCacheService
            ->method('getCacheForAccount')
            ->willReturn(new AccountCacheDto(0, [], []));

        $this->accountToTagRepository
            ->expects(once())
            ->method('getTagsByAccountIds')
            ->with([1, 2])
            ->willReturn(
                new QueryResult([
                    new Simple(['accountId' => 2, 'id' => 7, 'name' => 'beta']),
                    new Simple(['accountId' => 2, 'id' => 9, 'name' => 'gamma']),
                ])
            );

        $result = $this->accountSearchDataBuilder
            ->buildFrom(new QueryResult([$first, $second]))
            ->getDataAsArray();

        self::assertSame([], $result[0]->getTags());
        self::assertEquals(
            [new Item(['id' => 7, 'name' => 'beta']), new Item(['id' => 9, 'name' => 'gamma'])],
            array_values($result[1]->getTags())
        );
    }

    /**
     * @throws QueryException
     * @throws ConstraintException
     * @throws SPException
     */
    public function testBuildFromWithColorCacheException(): void
    {
        $accountSearchVData =
            array_map(static fn() => AccountDataGenerator::factory()->buildAccountSearchView(), range(0, 4));
        $numResults = count($accountSearchVData);

        $queryResult = new QueryResult($accountSearchVData);

        $this->accountToFavoriteService
            ->expects(once())
            ->method('getForUserId')
            ->with($this->context->getUserData()->id);

        $this->accountCacheService
            ->expects(exactly($numResults))
            ->method('getCacheForAccount')
            ->willReturn(new AccountCacheDto(0, [], []));

        $this->accountAclService
            ->expects(exactly($numResults))
            ->method('getAcl');

        // One query for the whole page, not one per result.
        $this->accountToTagRepository
            ->expects(once())
            ->method('getTagsByAccountIds')
            ->willReturn(new QueryResult([]));

        $this->fileCache
            ->expects(exactly($numResults))
            ->method('save')
            ->willThrowException(new FileException('test'));

        $this->accountSearchDataBuilder->buildFrom($queryResult);
    }

    /**
     * @throws Exception
     */
    public function testInitializeWithException(): void
    {
        $fileCache = $this->createMock(FileCacheService::class);

        $fileCache
            ->expects(once())
            ->method('load')
            ->willThrowException(new FileException('test'));

        new AccountSearchData(
            $this->context,
            $this->accountAclService,
            $this->accountToTagRepository,
            $this->accountToFavoriteService,
            $this->accountCacheService,
            $fileCache,
            $this->config->getConfigData(),
            $this->createStub(UriContextInterface::class)
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->accountAclService = $this->createMock(AccountAclService::class);
        $this->accountToTagRepository = $this->createMock(AccountToTagRepository::class);
        $this->accountToFavoriteService = $this->createMock(AccountToFavoriteService::class);
        $this->accountCacheService = $this->createMock(AccountCacheService::class);
        $this->fileCache = $this->createMock(FileCacheService::class);
        $this->fileCache
            ->expects(self::once())
            ->method('load');

        $uriContext = $this->createStub(UriContextInterface::class);

        $this->accountSearchDataBuilder =
            new AccountSearchData(
                $this->context,
                $this->accountAclService,
                $this->accountToTagRepository,
                $this->accountToFavoriteService,
                $this->accountCacheService,
                $this->fileCache,
                $this->config->getConfigData(),
                $uriContext
            );
    }
}
