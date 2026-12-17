<?php

declare(strict_types=1);

namespace SP\Tests\Unit\Application\Auth\Services;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use SP\Application\Auth\Services\AuthTokenAction;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;

/**
 * Class AuthTokenActionTest
 */
#[Group('unitary')]
class AuthTokenActionTest extends TestCase
{
    /**
     * A token is given one action, which the API asks for. The ones for users, profiles, files and
     * others were not offered, so nobody could call those methods.
     */
    public function testEveryActionOfTheApiCanBeGiven(): void
    {
        $acl = self::createStub(AclInterface::class);
        $acl->method('getInfoFor')->willReturnCallback(static fn(int $id): string => 'Action ' . $id);

        $offered = (new AuthTokenAction($acl))->getTokenActions();
        $controllers = glob(REAL_APP_ROOT . '/src/Infrastructure/Adapter/In/Api/Controllers/*/*Controller.php') ?: [];
        $asked = 0;

        foreach ($controllers as $controller) {
            preg_match_all(
                '/setupApi\(AclActionsInterface::(\w+)\)/',
                (string)file_get_contents($controller),
                $matches
            );

            foreach ($matches[1] as $name) {
                $id = (new ReflectionClassConstant(AclActionsInterface::class, $name))->getValue();

                self::assertSame('Action ' . $id, $offered[$id] ?? null, $name);
                $asked++;
            }
        }

        self::assertGreaterThan(50, $asked);
    }
}
