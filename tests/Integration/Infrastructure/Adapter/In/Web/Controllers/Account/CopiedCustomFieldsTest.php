<?php

declare(strict_types=1);

namespace SP\Tests\Integration\Infrastructure\Adapter\In\Web\Controllers\Account;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SP\Domain\Account\Models\AccountView;
use SP\Domain\Common\Models\Simple;
use SP\Application\CustomField\Ports\CustomFieldDataService;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Tests\Support\Generators\AccountDataGenerator;
use SP\Tests\Support\IntegrationTestCase;

/**
 * Class CopiedCustomFieldsTest
 */
#[Group('integration')]
class CopiedCustomFieldsTest extends IntegrationTestCase
{
    /**
     * The form of a copy starts with the values of the account, to be saved in the new one. The
     * encrypted ones came masked, and a mask is not saved: the copy was left without them.
     */
    #[Test]
    public function theFormOfACopyHasTheEncryptedValues(): void
    {
        $this->addDatabaseMapperResolver(
            AccountView::class,
            new QueryResult([AccountDataGenerator::factory()->buildAccountDataView()])
        );

        $customFields = self::createStub(CustomFieldDataService::class);
        $customFields->method('decrypt')->willReturn('the-secret-value');
        $customFields->method('getBy')->willReturn([
            new Simple([
                'required' => 0,
                'showInList' => 0,
                'help' => null,
                'definitionId' => 7,
                'definitionName' => 'PIN',
                'typeId' => 1,
                'typeName' => 'text',
                'typeText' => 'Text',
                'moduleId' => 1,
                'isEncrypted' => 1,
                'data' => 'encrypted',
                'key' => 'a-key',
            ]),
        ]);

        $container = $this->buildContainer(
            IntegrationTestCase::buildRequest('get', 'index.php', ['r' => 'account/copy/5']),
            [CustomFieldDataService::class => $customFields]
        );

        $this->expectOutputRegex('/the-secret-value/');

        IntegrationTestCase::runApp($container);
    }
}
