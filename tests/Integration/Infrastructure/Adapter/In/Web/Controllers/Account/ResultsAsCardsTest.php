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

namespace SP\Tests\Integration\Infrastructure\Adapter\In\Web\Controllers\Account;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SP\Application\Account\Ports\AccountAclService;
use SP\Domain\Account\Adapters\AccountPermission;
use SP\Domain\Account\Models\AccountSearchView;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\UserPreferences;
use SP\Tests\Support\BodyChecker;
use SP\Tests\Support\Generators\AccountDataGenerator;
use SP\Tests\Support\IntegrationTestCase;

/**
 * The global "results as cards" setting, for a user who never saved preferences of their own.
 */
#[Group('integration')]
class ResultsAsCardsTest extends IntegrationTestCase
{
    protected function getUserDataDto(): UserDto
    {
        return parent::getUserDataDto()->mutate(['preferences' => new UserPreferences()]);
    }

    protected function getConfigData(): array
    {
        return array_merge(parent::getConfigData(), ['isResultsAsCards' => true]);
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws Exception
     * @throws NotFoundExceptionInterface
     */
    #[Test]
    #[BodyChecker('outputCheckerCards')]
    public function cardsShowEveryActionWithoutAMenu(): void
    {
        $this->addDatabaseMapperResolver(
            AccountSearchView::class,
            QueryResult::withTotalNumRows([AccountDataGenerator::factory()->buildAccountSearchView()], 1)
        );

        // The harness grants no action on the rows, and the menu holds these three.
        $accountAcl = self::createStub(AccountAclService::class);
        $accountAcl->method('getAcl')->willReturnCallback(static function (int $actionId) {
            $accountPermission = new AccountPermission($actionId);
            $accountPermission->setCompiledAccountAccess(true);
            $accountPermission->setCompiledShowAccess(true);
            $accountPermission->setResultView(true);
            $accountPermission->setResultEdit(true);
            $accountPermission->setShowView(true);
            $accountPermission->setShowEdit(true);
            $accountPermission->setShowCopy(true);
            $accountPermission->setShowDelete(true);

            return $accountPermission;
        });

        IntegrationTestCase::runApp(
            $this->buildContainer(
                IntegrationTestCase::buildRequest('post', 'index.php', ['r' => 'account/search']),
                [AccountAclService::class => $accountAcl]
            )
        );
    }

    private function outputCheckerCards(string $output): void
    {
        self::assertStringContainsString('btn-action', $output);
        self::assertStringNotContainsString('actions-menu', $output);
    }
}
