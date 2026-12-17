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

namespace SP\Tests\Integration\Infrastructure\Adapter\In\Api\Controllers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Tests\Integration\Infrastructure\Adapter\In\Api\ApiTestCase;
use stdClass;

/**
 * REST API tests for the Client controllers.
 */
#[Group('integration')]
class ClientControllerTest extends ApiTestCase
{
    private const PARAMS = [
        'name' => 'API Client',
        'description' => "API test\ndescription",
    ];

    public function testCreateAction(): void
    {
        $r = $this->createClient(self::PARAMS);

        $this->assertSame(201, $r->status);
        $this->assertSame(5, $r->body->itemId);
        $this->assertSame('Client added', $r->body->message);
        $this->assertSame($r->body->itemId, $r->body->data->id);
        $this->assertSame(self::PARAMS['name'], $r->body->data->name);
        $this->assertSame(self::PARAMS['description'], $r->body->data->description);
    }

    private function createClient(?array $params = null): stdClass
    {
        return $this->callApi(AclActionsInterface::CLIENT_CREATE, $params ?? self::PARAMS);
    }

    public function testCreateActionDuplicated(): void
    {
        $r = $this->createClient(['name' => 'Google']);

        // The caller's mistake, and not a failure of the server.
        $this->assertSame(400, $r->status);
        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Duplicated client', $r->body->error->message);
    }

    /**
     * Names that differ only in case and punctuation are the same client: the unique key is on the
     * normalised name's hash. The check before the write compared the model's own hash, which
     * nothing sets, so only an identical name got this answer and the rest reached the unique
     * key as a generic "Duplicate entry".
     */
    public function testCreateActionRefusesANameThatDiffersOnlyInPunctuation(): void
    {
        $r = $this->createClient(['name' => 'go-OGLE']);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Duplicated client', $r->body->error->message);
    }

    public function testEditActionRefusesANameThatDiffersOnlyInPunctuation(): void
    {
        $id = $this->createClient(self::PARAMS)->body->itemId;

        $r = $this->callApi(AclActionsInterface::CLIENT_EDIT, ['id' => $id, 'name' => 'go-OGLE']);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Duplicated client', $r->body->error->message);
    }

    public function testCreateActionRequiredParameter(): void
    {
        $params = self::PARAMS;
        unset($params['name']);

        $r = $this->createClient($params);

        $this->assertSame(400, $r->status);
        $this->assertSame('Wrong parameters', $r->body->error->message);
        $this->assertStringContainsString('help', $r->body->error->detail);
    }

    public function testViewAction(): void
    {
        $id = $this->createClient(self::PARAMS)->body->itemId;

        $r = $this->callApi(AclActionsInterface::CLIENT_VIEW, ['id' => $id]);

        $this->assertSame(200, $r->status);
        $this->assertSame(1, $r->body->count);

        $item = $r->body->data->data;
        $this->assertSame(self::PARAMS['name'], $item->name);
        $this->assertSame(self::PARAMS['description'], $item->description);
        $this->assertNull($item->customFields);
        $this->assertIsArray($item->links);
        $this->assertSame('self', $item->links[0]->rel);
        $this->assertNotEmpty($item->links[0]->uri);
    }

    public function testViewActionNonExistant(): void
    {
        $r = $this->callApi(AclActionsInterface::CLIENT_VIEW, ['id' => 10]);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Client not found', $r->body->error->message);
    }

    /**
     * `customFields=1` is the only parameter that changes what the controller does, not merely
     * what it returns: `CLIENT_VIEW` carries a vault (it is one of the `CAN_USE_SECURE_TOKEN_ACTIONS`
     * that mint a token holding the master password), and asking for custom fields is what makes
     * the controller call `requireMasterPass()` to open it before including them. Without a test
     * that actually sets the flag, that branch — and the vault it depends on — never runs, even
     * though `testViewAction()` above already proves the flag defaults to off.
     */
    public function testViewActionWithCustomFields(): void
    {
        $id = $this->createClient(self::PARAMS)->body->itemId;

        $r = $this->callApi(AclActionsInterface::CLIENT_VIEW, ['id' => $id, 'customFields' => '1']);

        $this->assertSame(200, $r->status);

        $item = $r->body->data->data;
        $this->assertObjectHasProperty('data', $item->customFields, 'the include must actually run');
        $this->assertIsArray($item->customFields->data);
    }

    public function testEditAction(): void
    {
        $id = $this->createClient(self::PARAMS)->body->itemId;

        $params = [
            'id' => $id,
            'name' => 'API Client edit',
            'description' => "API test\ndescription\nedit",
        ];

        $r = $this->callApi(AclActionsInterface::CLIENT_EDIT, $params);

        $this->assertSame(200, $r->status);
        $this->assertSame('Client updated', $r->body->message);
        $this->assertSame($id, $r->body->itemId);

        $view = $this->callApi(AclActionsInterface::CLIENT_VIEW, ['id' => $id]);
        $item = $view->body->data->data;
        $this->assertSame($params['name'], $item->name);
        $this->assertSame($params['description'], $item->description);
    }

    public function testEditActionDuplicated(): void
    {
        $id = $this->createClient(self::PARAMS)->body->itemId;

        $r = $this->callApi(AclActionsInterface::CLIENT_EDIT, ['id' => $id, 'name' => 'Google']);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Duplicated client', $r->body->error->message);
    }

    public function testEditActionRequiredParameters(): void
    {
        $id = $this->createClient(self::PARAMS)->body->itemId;

        $r = $this->callApi(AclActionsInterface::CLIENT_EDIT, ['id' => $id]);

        $this->assertSame(400, $r->status);
        $this->assertSame('Wrong parameters', $r->body->error->message);
        $this->assertStringContainsString('help', $r->body->error->detail);
    }

    /**
     * An edit whose id matches nothing is reported as the failure it is, rather than answered with
     * a success for an update that touched no rows.
     */
    public function testEditActionNonExistant(): void
    {
        $params = [
            'id' => 10,
            'name' => 'API Client edit',
            'description' => "API test\ndescription\nedit",
        ];

        $r = $this->callApi(AclActionsInterface::CLIENT_EDIT, $params);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Client not found', $r->body->error->message);
    }

    #[DataProvider('searchProvider')]
    public function testSearchActionByFilter(array $filter, int $resultsCount): void
    {
        $r = $this->callApi(AclActionsInterface::CLIENT_SEARCH, $filter);

        $this->assertSame(200, $r->status);
        $this->assertSame($resultsCount, $r->body->count);
        $this->assertCount($resultsCount, $r->body->data);
    }

    public function testDeleteAction(): void
    {
        $id = $this->createClient()->body->itemId;

        $r = $this->callApi(AclActionsInterface::CLIENT_DELETE, ['id' => $id]);

        $this->assertSame(200, $r->status);
        $this->assertSame('Client deleted', $r->body->message);
        $this->assertSame($id, $r->body->itemId);
    }

    public function testDeleteActionNonExistant(): void
    {
        $r = $this->callApi(AclActionsInterface::CLIENT_DELETE, ['id' => 10]);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Client not found', $r->body->error->message);
    }

    public function testDeleteActionWithoutId(): void
    {
        $r = $this->callApi(AclActionsInterface::CLIENT_DELETE, []);

        $this->assertSame(404, $r->status);
        $this->assertSame('Client not found', $r->body->error->message);
    }

    public static function searchProvider(): array
    {
        return [
            [[], 4],
            [['count' => 1], 1],
            [['text' => 'Google'], 1],
            [['text' => 'Inc'], 3],
            [['text' => 'Spotify'], 0],
        ];
    }

    /**
     * What an edit does not send stays as it was; what it sends empty is cleared.
     */
    public function testEditActionKeepsWhatItIsNotSent(): void
    {
        $id = $this->createClient(['name' => 'Keeps', 'description' => 'A description', 'global' => 1])->body->itemId;

        $this->assertSame(
            200,
            $this->callApi(AclActionsInterface::CLIENT_EDIT, ['id' => $id, 'name' => 'Renamed'])->status
        );

        $item = $this->callApi(AclActionsInterface::CLIENT_VIEW, ['id' => $id])->body->data->data;
        $this->assertSame('Renamed', $item->name);
        $this->assertSame('A description', $item->description);
        $this->assertSame(1, (int)$item->isGlobal);

        $this->callApi(AclActionsInterface::CLIENT_EDIT, ['id' => $id, 'name' => 'Renamed', 'description' => '']);

        $item = $this->callApi(AclActionsInterface::CLIENT_VIEW, ['id' => $id])->body->data->data;
        $this->assertSame('', (string)$item->description);
    }
}
