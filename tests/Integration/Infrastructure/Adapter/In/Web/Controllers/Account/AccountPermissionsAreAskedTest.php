<?php

declare(strict_types=1);

namespace SP\Tests\Integration\Infrastructure\Adapter\In\Web\Controllers\Account;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Application\Account\Ports\AccountService;
use SP\Domain\Core\Acl\AclInterface;
use SP\Tests\Support\IntegrationTestCase;

/**
 * What the profile does not grant is refused by the action, not only left out of the screen
 */
#[Group('integration')]
class AccountPermissionsAreAskedTest extends IntegrationTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function routes(): array
    {
        return [
            'create' => ['account/saveCreate'],
            'copy' => ['account/saveCopy'],
            'edit' => ['account/saveEdit/1'],
            'change the password' => ['account/saveEditPass/1'],
            'restore' => ['account/saveEditRestore/1/1'],
            'delete' => ['account/saveDelete/1'],
        ];
    }

    /**
     * Somebody who may only view could do all of it by calling the action.
     */
    #[Test]
    #[DataProvider('routes')]
    public function aProfileThatOnlyViewsChangesNothing(string $route): void
    {
        $accountService = $this->createMock(AccountService::class);

        foreach (['create', 'update', 'editPassword', 'restoreModified', 'delete'] as $method) {
            $accountService->expects($this->never())->method($method);
        }

        $acl = self::createStub(AclInterface::class);
        $acl->method('checkUserAccess')->willReturn(false);

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('post', 'index.php', ['r' => $route]),
            [AccountService::class => $accountService, AclInterface::class => $acl]
        );

        $this->expectOutputRegex('/You don\'t have permission to access this page/');

        IntegrationTestCase::runApp($container);
    }
}
