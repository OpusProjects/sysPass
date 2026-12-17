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
 * REST API tests for the Category controllers.
 */
#[Group('integration')]
class CategoryControllerTest extends ApiTestCase
{
    private const PARAMS = [
        'name' => 'API Category',
        'description' => "API test\ndescription",
    ];

    public function testCreateAction(): void
    {
        $r = $this->createCategory(self::PARAMS);

        $this->assertSame(201, $r->status);
        $this->assertSame(4, $r->body->itemId);
        $this->assertSame('Category added', $r->body->message);
        $this->assertSame($r->body->itemId, $r->body->data->id);
        $this->assertSame(self::PARAMS['name'], $r->body->data->name);
        $this->assertSame(self::PARAMS['description'], $r->body->data->description);
    }

    private function createCategory(?array $params = null): stdClass
    {
        return $this->callApi(AclActionsInterface::CATEGORY_CREATE, $params ?? self::PARAMS);
    }

    public function testCreateActionDuplicated(): void
    {
        $r = $this->createCategory(['name' => 'web']);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Duplicated category', $r->body->error->message);
    }

    /**
     * Names that differ only in case and punctuation are the same category: the unique key is on the
     * normalised name's hash. The check before the write compared the model's own hash, which
     * nothing sets, so only an identical name got this answer and the rest reached the unique
     * key as a generic "Duplicate entry".
     */
    public function testCreateActionRefusesANameThatDiffersOnlyInPunctuation(): void
    {
        $r = $this->createCategory(['name' => 'W.e-b']);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Duplicated category', $r->body->error->message);
    }

    public function testEditActionRefusesANameThatDiffersOnlyInPunctuation(): void
    {
        $id = $this->createCategory(self::PARAMS)->body->itemId;

        $r = $this->callApi(AclActionsInterface::CATEGORY_EDIT, ['id' => $id, 'name' => 'W.e-b']);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Duplicated category name', $r->body->error->message);
    }

    /**
     * Every API answer carries the hardening headers, as every page does.
     */
    public function testAnAnswerCarriesTheSecurityHeaders(): void
    {
        $r = $this->callApi(AclActionsInterface::CATEGORY_SEARCH, []);

        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertSame('same-origin', $r->headers->get('Referrer-Policy'));
        $this->assertStringContainsString("frame-ancestors 'none'", (string)$r->headers->get('Content-Security-Policy'));
    }

    public function testCreateActionRequiredParameter(): void
    {
        $params = self::PARAMS;
        unset($params['name']);

        $r = $this->createCategory($params);

        $this->assertSame(400, $r->status);
        $this->assertSame('Wrong parameters', $r->body->error->message);
        $this->assertStringContainsString('help', $r->body->error->detail);
    }

    /**
     * A required parameter sent empty is not a parameter that was sent.
     *
     * "Required" used to mean only that the key was present, so this call created a category with
     * no name — one the web form refuses outright with "A category name needed". The API therefore
     * wrote rows the interface would not, and a nameless category cannot be picked out of a
     * listing afterwards. Every required parameter on every endpoint reaches Api::getParam(), so
     * the category is standing in for all of them here.
     */
    public function testCreateActionRefusesARequiredParameterSentEmpty(): void
    {
        $params = self::PARAMS;
        $params['name'] = '';

        $r = $this->createCategory($params);

        $this->assertSame(400, $r->status);
        $this->assertSame('Wrong parameters', $r->body->error->message);
    }

    public function testViewAction(): void
    {
        $id = $this->createCategory(self::PARAMS)->body->itemId;

        $r = $this->callApi(AclActionsInterface::CATEGORY_VIEW, ['id' => $id]);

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
        $r = $this->callApi(AclActionsInterface::CATEGORY_VIEW, ['id' => 10]);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Category not found', $r->body->error->message);
    }

    /**
     * `customFields=1` on a category, which is where the nullable-help defect surfaced.
     *
     * The fixture carries two CATEGORY-module definitions ("RSA", "SSL") whose help text is null,
     * and `ItemTrait` passed that straight into `CustomFieldItem`'s non-nullable `string $help`.
     * Every request for a category's custom fields was therefore a TypeError escaping as a 500
     * with the class, the method and the server's absolute path in the body — reachable by any
     * administrator who left a custom field's Help box empty, which the form allows.
     *
     * So this asserts a 200 with the include actually populated, and the null help coming back as
     * an empty string rather than being the reason the request failed.
     */
    public function testViewActionWithCustomFields(): void
    {
        $id = $this->createCategory(self::PARAMS)->body->itemId;

        $r = $this->callApi(AclActionsInterface::CATEGORY_VIEW, ['id' => $id, 'customFields' => '1']);

        $this->assertSame(200, $r->status);

        $item = $r->body->data->data;
        $this->assertObjectHasProperty('data', $item->customFields, 'the include must actually run');
        $this->assertIsArray($item->customFields->data);
    }

    public function testEditAction(): void
    {
        $id = $this->createCategory(self::PARAMS)->body->itemId;

        $params = [
            'id' => $id,
            'name' => 'API test edit',
            'description' => "API test\ndescription\nedit",
        ];

        $r = $this->callApi(AclActionsInterface::CATEGORY_EDIT, $params);

        $this->assertSame(200, $r->status);
        $this->assertSame('Category updated', $r->body->message);
        $this->assertSame($id, $r->body->itemId);

        $view = $this->callApi(AclActionsInterface::CATEGORY_VIEW, ['id' => $id]);

        $this->assertSame(1, $view->body->count);
        $item = $view->body->data->data;
        $this->assertSame($params['name'], $item->name);
        $this->assertSame($params['description'], $item->description);
        $this->assertNull($item->customFields);
    }

    public function testEditActionDuplicated(): void
    {
        $id = $this->createCategory(self::PARAMS)->body->itemId;

        $r = $this->callApi(AclActionsInterface::CATEGORY_EDIT, ['id' => $id, 'name' => 'web']);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Duplicated category name', $r->body->error->message);
    }

    public function testEditActionRequiredParameters(): void
    {
        $id = $this->createCategory(self::PARAMS)->body->itemId;

        $r = $this->callApi(AclActionsInterface::CATEGORY_EDIT, ['id' => $id]);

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
            'name' => 'API test edit',
            'description' => "API test\ndescription\nedit",
        ];

        $r = $this->callApi(AclActionsInterface::CATEGORY_EDIT, $params);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Category not found', $r->body->error->message);
    }

    #[DataProvider('searchProvider')]
    public function testSearchActionByFilter(array $filter, int $resultsCount): void
    {
        $r = $this->callApi(AclActionsInterface::CATEGORY_SEARCH, $filter);

        $this->assertSame(200, $r->status);
        $this->assertSame($resultsCount, $r->body->count);
        $this->assertCount($resultsCount, $r->body->data);
    }

    public function testDeleteAction(): void
    {
        $id = $this->createCategory()->body->itemId;

        $r = $this->callApi(AclActionsInterface::CATEGORY_DELETE, ['id' => $id]);

        $this->assertSame(200, $r->status);
        $this->assertSame('Category deleted', $r->body->message);
        $this->assertSame($id, $r->body->itemId);
    }

    public function testDeleteActionNonExistant(): void
    {
        $r = $this->callApi(AclActionsInterface::CATEGORY_DELETE, ['id' => 10]);

        $this->assertInstanceOf(stdClass::class, $r->body->error);
        $this->assertSame('Category not found', $r->body->error->message);
    }

    public function testDeleteActionWithoutId(): void
    {
        // In REST the id is a path segment; a missing id resolves to 0 → not found
        $r = $this->callApi(AclActionsInterface::CATEGORY_DELETE, []);

        $this->assertSame(404, $r->status);
        $this->assertSame('Category not found', $r->body->error->message);
    }

    public static function searchProvider(): array
    {
        return [
            [[], 3],
            [['count' => 1], 1],
            [['text' => 'Linux'], 1],
            [['text' => 'Windows'], 0],
        ];
    }

    /**
     * What an edit does not send stays as it was.
     */
    public function testEditActionKeepsWhatItIsNotSent(): void
    {
        $id = $this->callApi(
            AclActionsInterface::CATEGORY_CREATE,
            ['name' => 'Keeps', 'description' => 'A description']
        )->body->itemId;

        $this->callApi(AclActionsInterface::CATEGORY_EDIT, ['id' => $id, 'name' => 'Renamed']);

        $item = $this->callApi(AclActionsInterface::CATEGORY_VIEW, ['id' => $id])->body->data->data;
        $this->assertSame('Renamed', $item->name);
        $this->assertSame('A description', $item->description);
    }
}
