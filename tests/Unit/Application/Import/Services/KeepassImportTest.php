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

namespace SP\Tests\Unit\Application\Import\Services;

use PHPUnit\Framework\Attributes\TestWith;
use DOMDocument;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Application\Account\Ports\AccountPresetService;
use SP\Application\Account\Ports\AccountService;
use SP\Domain\Category\Models\Category;
use SP\Application\Category\Ports\CategoryService;
use SP\Domain\Client\Models\Client;
use SP\Application\Client\Ports\ClientService;
use SP\Application\Config\Ports\ConfigService;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Import\Services\ImportException;
use SP\Domain\Import\Dtos\ImportParamsDto;
use SP\Application\Import\Services\ImportHelper;
use SP\Application\Import\Services\KeepassImport;
use SP\Application\Tag\Ports\TagService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class KeepassImportTest
 *
 */
#[Group('unitary')]
class KeepassImportTest extends UnitaryTestCase
{

    private const KEEPASS_FILE = RESOURCE_PATH . DIRECTORY_SEPARATOR . 'import' . DIRECTORY_SEPARATOR .
                                 'data_keepass.xml';
    private const KEEPASS_EMPTY_GROUP_FILE = RESOURCE_PATH . DIRECTORY_SEPARATOR . 'import' .
                                             DIRECTORY_SEPARATOR . 'data_keepass_empty_group.xml';
    private KeepassImport              $keepassImport;
    private AccountService|MockObject  $accountService;
    private MockObject|CategoryService $categoryService;
    private ClientService|MockObject   $clientService;
    private AccountPresetService|MockObject    $accountPresetService;

    /**
     * @throws Exception
     * @throws SPException
     */
    public function testDoImport()
    {
        $importParamsDto = $this->createStub(ImportParamsDto::class);

        $this->clientService
            ->expects(self::once())
            ->method('getByName')
            ->with('KeePass')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::once())
            ->method('create')
            ->with(self::callback(static fn(Client $client) => $client->getName() === 'KeePass'))
            ->willReturn(100);

        $this->categoryService
            ->expects(self::exactly(9))
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->categoryService
            ->expects(self::exactly(9))
            ->method('create')
            ->with(
                self::callback(
                    static fn(Category $category) => !empty($category->getName()) &&
                                                     $category->getDescription() === 'KeePass'
                )
            )
            ->willReturn(200);

        $this->accountService
            ->expects(self::exactly(5))
            ->method('create');

        $this->keepassImport->doImport($importParamsDto);
    }

    /**
     * @throws Exception
     * @throws SPException
     */
    public function testDoImportWithAccountException()
    {
        $importParamsDto = $this->createStub(ImportParamsDto::class);

        $this->clientService
            ->expects(self::once())
            ->method('getByName')
            ->with('KeePass')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::once())
            ->method('create')
            ->with(self::callback(static fn(Client $client) => $client->getName() === 'KeePass'))
            ->willReturn(100);

        $this->categoryService
            ->expects(self::exactly(9))
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->categoryService
            ->expects(self::exactly(9))
            ->method('create')
            ->with(
                self::callback(
                    static fn(Category $category) => !empty($category->getName()) &&
                                                     $category->getDescription() === 'KeePass'
                )
            )
            ->willReturn(200);

        // The first account that cannot be written aborts the import: its transaction joined
        // the import's and rolled back everything before it, so carrying on would commit the rest
        // on their own and report a partial import as done.
        $this->accountService
            ->expects(self::once())
            ->method('create')
            ->willThrowException(SPException::error('test'));

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('test');

        $this->keepassImport->doImport($importParamsDto);
    }

    /**
     * An empty <Name/> has no child text node, so DOMNodeList::item(0) returns null. That used
     * to reach setItem(string $groupName) and fatal; the group is simply skipped instead.
     *
     * @throws Exception
     * @throws SPException
     */
    public function testDoImportWithEmptyGroupName()
    {
        $importParamsDto = $this->createStub(ImportParamsDto::class);

        $this->clientService
            ->expects(self::once())
            ->method('getByName')
            ->with('KeePass')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::once())
            ->method('create')
            ->willReturn(100);

        $this->categoryService
            ->expects(self::exactly(8))
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->accountService
            ->expects(self::exactly(5))
            ->method('create');

        // One fewer category than the intact fixture's 9: the nameless group is skipped, and
        // no category is ever created with an empty name.
        $this->categoryService
            ->expects(self::exactly(8))
            ->method('create')
            ->with(self::callback(static fn(Category $category) => !empty($category->getName())))
            ->willReturn(200);

        $document = new DOMDocument();
        $document->load(self::KEEPASS_EMPTY_GROUP_FILE, LIBXML_NOBLANKS);

        $importHelper = new ImportHelper(
            $this->accountService,
            $this->categoryService,
            $this->clientService,
            $this->createStub(TagService::class),
            $this->createStub(ConfigService::class),
            $this->accountPresetService
        );

        $keepassImport = new KeepassImport(
            $this->application,
            $importHelper,
            $this->createStub(CryptInterface::class),
            $document
        );

        $keepassImport->doImport($importParamsDto);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->accountService = $this->createMock(AccountService::class);
        $this->categoryService = $this->createMock(CategoryService::class);
        $this->clientService = $this->createMock(ClientService::class);

        $this->accountPresetService = $this->createStub(AccountPresetService::class);
        // The lifetime clamp runs on import; by default it changes nothing.
        $this->accountPresetService->method('checkPasswordExpiry')->willReturnArgument(0);

        $importHelper = new ImportHelper(
            $this->accountService,
            $this->categoryService,
            $this->clientService,
            $this->createStub(TagService::class),
            $this->createStub(ConfigService::class),
            $this->accountPresetService
        );

        $crypt = $this->createStub(CryptInterface::class);

        $document = new DOMDocument();
        $document->load(self::KEEPASS_FILE, LIBXML_NOBLANKS);

        $this->keepassImport = new KeepassImport($this->application, $importHelper, $crypt, $document);
    }

    /**
     * Every entry gets in, whatever its group is called.
     *
     * @throws Exception
     * @throws SPException
     */
    #[TestWith(['2024', '2024'])]
    #[TestWith([' Servers ', 'Servers'])]
    #[TestWith(['', 'KeePass'])]
    public function testDoImportTakesTheEntriesOfEveryGroup(string $groupName, string $categoryName)
    {
        $document = new DOMDocument();
        $document->loadXML(
            '<KeePassFile><Root><Group><Name>' . $groupName . '</Name><Entry>'
            . '<String><Key>Title</Key><Value>An entry</Value></String>'
            . '</Entry></Group></Root></KeePassFile>'
        );

        $this->clientService->method('getByName')->willReturn(new Client(['id' => 1]));
        $this->categoryService
            ->expects(self::once())
            ->method('getByName')
            ->with($categoryName)
            ->willReturn(new Category(['id' => 2]));
        $this->accountService
            ->expects(self::once())
            ->method('create')
            ->with(self::callback(static fn($dto) => $dto->name === 'An entry' && $dto->categoryId === 2))
            ->willReturn(1);

        $importHelper = new ImportHelper(
            $this->accountService,
            $this->categoryService,
            $this->clientService,
            $this->createStub(TagService::class),
            $this->createStub(ConfigService::class),
            $this->accountPresetService
        );

        (new KeepassImport(
            $this->application,
            $importHelper,
            $this->createStub(CryptInterface::class),
            $document
        ))->doImport($this->createStub(ImportParamsDto::class));
    }
}
