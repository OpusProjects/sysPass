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

namespace SP\Tests\Integration\Infrastructure\Adapter\In\Api\Controllers;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\Group;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Tests\Integration\Infrastructure\Adapter\In\Api\ApiTestCase;
use stdClass;

use function SP\Tests\getDbHandler;

/**
 * Covers the custom-field definition endpoints over the REST API. None of them had tests.
 *
 * A definition decides what is collected on an account and whether it is stored encrypted, so
 * these run against the real database rather than a stubbed one.
 */
#[Group('integration')]
class CustomFieldControllerTest extends ApiTestCase
{
    private const PARAMS = [
        'name' => 'API custom field',
        'typeId' => 1,
        'moduleId' => 1, // Accounts
        'help' => 'Some help',
    ];

    public function testCreateAction(): void
    {
        $r = $this->createField();

        $this->assertSame(201, $r->status);
        $this->assertSame('Custom field added', $r->body->message);
        $this->assertGreaterThan(0, $r->body->itemId);
    }

    /**
     * A module the field could belong to: `moduleId` 0 passed the required check and was stored as
     * a definition attached to nothing, which the web form has always refused.
     */
    public function testCreateActionRefusesAModuleCustomFieldsDoNotBelongTo(): void
    {
        $r = $this->callApi(AclActionsInterface::CUSTOMFIELD_CREATE, ['moduleId' => 0] + self::PARAMS);

        $this->assertSame(400, $r->status);
        $this->assertSame('Field module not set', $r->body->error->message);
    }

    /**
     * The name, type and module are all required: a definition missing any of them describes
     * nothing the UI could render.
     */
    public function testCreateActionRequiredParameters(): void
    {
        $r = $this->callApi(AclActionsInterface::CUSTOMFIELD_CREATE, []);

        $this->assertSame(400, $r->status);
        $this->assertSame('Wrong parameters', $r->body->error->message);
        $this->assertStringContainsString('name', $r->body->error->detail);
        $this->assertStringContainsString('typeId', $r->body->error->detail);
        $this->assertStringContainsString('moduleId', $r->body->error->detail);
    }

    public function testViewAction(): void
    {
        $id = $this->createField()->body->itemId;

        $r = $this->callApi(AclActionsInterface::CUSTOMFIELD_VIEW, ['id' => $id]);

        $this->assertSame(200, $r->status);
        $this->assertSame(self::PARAMS['name'], $r->body->data->name);
    }

    public function testViewActionNonExistant(): void
    {
        $r = $this->callApi(AclActionsInterface::CUSTOMFIELD_VIEW, ['id' => 10000]);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
    }

    public function testEditAction(): void
    {
        $id = $this->createField()->body->itemId;

        $r = $this->callApi(
            AclActionsInterface::CUSTOMFIELD_EDIT,
            ['id' => $id, 'name' => 'API custom field edited', 'typeId' => 1, 'moduleId' => 1]
        );

        $this->assertSame(200, $r->status);
        $this->assertSame('Custom field updated', $r->body->message);

        $view = $this->callApi(AclActionsInterface::CUSTOMFIELD_VIEW, ['id' => $id]);

        $this->assertSame('API custom field edited', $view->body->data->name);
    }

    public function testDeleteAction(): void
    {
        $id = $this->createField()->body->itemId;

        $r = $this->callApi(AclActionsInterface::CUSTOMFIELD_DELETE, ['id' => $id]);

        $this->assertSame(200, $r->status);
        $this->assertSame('Custom field removed', $r->body->message);

        $view = $this->callApi(AclActionsInterface::CUSTOMFIELD_VIEW, ['id' => $id]);

        $this->assertInstanceOf(stdClass::class, $view->body->error, 'a removed definition is gone');
    }

    public function testSearchAction(): void
    {
        $this->createField();

        $r = $this->callApi(AclActionsInterface::CUSTOMFIELD_SEARCH, ['text' => 'API custom field']);

        $this->assertSame(200, $r->status);
        $this->assertGreaterThan(0, $r->body->count);
    }

    private function createField(?array $params = null): stdClass
    {
        return $this->callApi(AclActionsInterface::CUSTOMFIELD_CREATE, $params ?? self::PARAMS);
    }

    /**
     * The custom fields of an item go with it. They stayed, with whatever secret they held, and an
     * account's stayed readable to nobody but still in the database.
     */
    #[TestWith([AclActionsInterface::CLIENT, AclActionsInterface::CLIENT_CREATE, AclActionsInterface::CLIENT_DELETE, []])]
    #[TestWith([AclActionsInterface::CATEGORY, AclActionsInterface::CATEGORY_CREATE, AclActionsInterface::CATEGORY_DELETE, []])]
    #[TestWith([AclActionsInterface::GROUP, AclActionsInterface::GROUP_CREATE, AclActionsInterface::GROUP_DELETE, []])]
    #[TestWith([AclActionsInterface::USER, AclActionsInterface::USER_CREATE, AclActionsInterface::USER_DELETE, ['login' => 'cf', 'pass' => 'cf', 'email' => 'cf@example.com', 'userGroupId' => 1, 'userProfileId' => 1]])]
    #[TestWith([AclActionsInterface::ACCOUNT, AclActionsInterface::ACCOUNT_CREATE, AclActionsInterface::ACCOUNT_DELETE, ['clientId' => 1, 'categoryId' => 1, 'pass' => 'cf', 'userId' => 1, 'userGroupId' => 1]])]
    public function testDeletingAnItemDeletesItsCustomFields(int $module, int $create, int $delete, array $params): void
    {
        $id = $this->callApi($create, ['name' => 'With fields'] + $params)->body->itemId;

        $connection = getDbHandler()->getConnection();
        $connection->exec(
            sprintf('INSERT INTO `CustomFieldData` VALUES (%d, %d, 1, \'a value\', NULL)', $module, $id)
        );

        $this->assertSame(200, $this->callApi($delete, ['id' => $id])->status);

        $this->assertSame(
            0,
            (int)$connection
                ->query(sprintf('SELECT COUNT(*) FROM `CustomFieldData` WHERE moduleId = %d AND itemId = %d', $module, $id))
                ->fetchColumn()
        );
    }
}
