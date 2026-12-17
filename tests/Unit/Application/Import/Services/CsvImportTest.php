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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\InvokedCount;
use SP\Domain\Account\Dtos\AccountCreateDto;
use SP\Application\Account\Ports\AccountPresetService;
use SP\Application\Account\Ports\AccountService;
use SP\Domain\Category\Models\Category;
use SP\Application\Category\Ports\CategoryService;
use SP\Domain\Client\Models\Client;
use SP\Application\Client\Ports\ClientService;
use SP\Application\Config\Ports\ConfigService;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\File\Ports\FileHandlerInterface;
use SP\Domain\Import\Dtos\CsvImportParamsDto;
use SP\Application\Import\Services\CsvImport;
use SP\Domain\Import\Services\ImportException;
use SP\Application\Import\Services\ImportHelper;
use SP\Application\Tag\Ports\TagService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Core\Exceptions\FileException;
use SP\Tests\Support\UnitaryTestCase;

/**
 * Class CsvImportTest
 *
 */
#[Group('unitary')]
class CsvImportTest extends UnitaryTestCase
{

    private AccountService|MockObject       $accountService;
    private MockObject|CategoryService      $categoryService;
    private ClientService|MockObject        $clientService;
    private AccountPresetService|MockObject    $accountPresetService;
    /** @var int|null What the lifetime clamp should answer with, when a test cares. */
    private ?int                               $clampTo = null;
    private FileHandlerInterface|MockObject $fileHandler;
    private CsvImport                       $csvImport;


    /**
     * @throws ImportException
     * @throws FileException
     */
    public function testDoImport()
    {
        $params = new CsvImportParamsDto($this->fileHandler, 1, 1);
        $accounts = static function () {
            yield ['Account_name', 'Client_name_1', 'Category_name_1', 'a_url', 'a_login', 'a_password', 'a_note'];
            yield ['Account_name', 'Client_name_2', 'Category_name_2', 'a_url', 'a_login', 'a_password', 'a_note'];
        };

        $this->fileHandler
            ->expects(self::once())
            ->method('readFromCsv')
            ->with($params->getDelimiter())
            ->willReturnCallback($accounts);

        $this->clientService
            ->expects(self::exactly(2))
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $clientServiceCounter = new InvokedCount(2);

        $this->clientService
            ->expects($clientServiceCounter)
            ->method('create')
            ->with(
                new Callback(static function (Client $client) use ($clientServiceCounter) {
                    return ($clientServiceCounter->numberOfInvocations() === 1 &&
                            $client->getName() === 'Client_name_1') ||
                           ($clientServiceCounter->numberOfInvocations() === 2 &&
                            $client->getName() === 'Client_name_2');
                })
            )
            ->willReturn(100);

        $this->categoryService
            ->expects(self::exactly(2))
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $categoryServiceCounter = new InvokedCount(2);

        $this->categoryService
            ->expects($categoryServiceCounter)
            ->method('create')
            ->with(
                new Callback(static function (Category $category) use ($categoryServiceCounter) {
                    return ($categoryServiceCounter->numberOfInvocations() === 1 &&
                            $category->getName() === 'Category_name_1')
                           || ($categoryServiceCounter->numberOfInvocations() === 2 &&
                               $category->getName() === 'Category_name_2');
                })
            )
            ->willReturn(200);

        $this->accountService
            ->expects(self::exactly(2))
            ->method('create')
            ->with(
                new Callback(static function (AccountCreateDto $dto) {
                    return $dto->name === 'Account_name'
                           && $dto->login === 'a_login'
                           && $dto->clientId === 100
                           && $dto->categoryId === 200
                           && $dto->pass === 'a_password'
                           && $dto->notes === 'a_note'
                           && $dto->url === 'a_url';
                })
            );

        $this->csvImport->doImport($params);
    }

    /**
     * An imported account is subject to the password lifetime.
     *
     * Every other door that creates an account asks the preset service to clamp passDateChange to
     * the policy's lifetime — the web form, and the API's create and edit-pass. The importers went
     * straight to AccountService::create(), which applies the permission and privacy presets but
     * has never applied the password ones, so a fixed policy saying passwords expire after ninety
     * days said nothing at all about the several thousand accounts that arrived through a CSV.
     *
     * The stored account is whatever the clamp returned, not the DTO the importer built.
     *
     * @throws ImportException
     * @throws FileException
     */
    public function testAnImportedAccountIsSubjectToThePasswordLifetime()
    {
        $params = new CsvImportParamsDto($this->fileHandler, 1, 1);

        $this->fileHandler
            ->expects(self::once())
            ->method('readFromCsv')
            ->willReturnCallback(
                static function () {
                    yield ['Account_name', 'Client_name', 'Category_name', 'a_url', 'a_login', 'a_password', 'a_note'];
                }
            );

        $this->clientService->expects(self::once())->method('getByName')->willThrowException(NoSuchItemException::error('test'));
        $this->clientService->expects(self::once())->method('create')->willReturn(100);
        $this->categoryService->expects(self::once())->method('getByName')->willThrowException(NoSuchItemException::error('test'));
        $this->categoryService->expects(self::once())->method('create')->willReturn(200);

        $clamped = 1_234_567_890;

        $this->clampTo = $clamped;

        $this->accountService
            ->expects(self::once())
            ->method('create')
            ->with(
                new Callback(static fn(AccountCreateDto $dto): bool => $dto->passDateChange === $clamped)
            );

        $this->csvImport->doImport($params);
    }

    /**
     * @throws ImportException
     * @throws FileException
     */
    public function testDoImportWithTrailingBlankLine()
    {
        $params = new CsvImportParamsDto($this->fileHandler, 1, 1);
        $accounts = static function () {
            yield ['Account_name', 'Client_name_1', 'Category_name_1', 'a_url', 'a_login', 'a_password', 'a_note'];
            yield ['Account_name', 'Client_name_2', 'Category_name_2', 'a_url', 'a_login', 'a_password', 'a_note'];
            // What SplFileObject::fgetcsv() yields for the trailing newline that
            // virtually every editor/Excel export leaves at the end of the file.
            yield [null];
        };

        $this->fileHandler
            ->expects(self::once())
            ->method('readFromCsv')
            ->with($params->getDelimiter())
            ->willReturnCallback($accounts);

        $this->clientService
            ->expects(self::exactly(2))
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::exactly(2))
            ->method('create')
            ->willReturn(100);

        $this->categoryService
            ->expects(self::exactly(2))
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->categoryService
            ->expects(self::exactly(2))
            ->method('create')
            ->willReturn(200);

        $this->accountService
            ->expects(self::exactly(2))
            ->method('create');

        $this->csvImport->doImport($params);
    }

    /**
     * @throws ImportException
     * @throws FileException
     */
    public function testDoImportWithWrongFields()
    {
        $params = new CsvImportParamsDto($this->fileHandler, 1, 1);
        $accounts = static function () {
            yield ['Account_name', 'Client_name', 'Category_name', 'a_url', 'a_login', 'a_password'];
            yield ['Account_name', 'Client_name', 'Category_name', 'a_url', 'a_login', 'a_password', 'a_note'];
        };

        $this->fileHandler
            ->expects(self::once())
            ->method('readFromCsv')
            ->with($params->getDelimiter())
            ->willReturnCallback($accounts);

        $this->clientService
            ->expects(self::never())
            ->method('create');

        $this->categoryService
            ->expects(self::never())
            ->method('create');

        $this->accountService
            ->expects(self::never())
            ->method('create');

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Wrong number of fields (6)');

        $this->csvImport->doImport($params);
    }

    /**
     * @throws ImportException
     * @throws FileException
     */
    public function testDoImportWithoutLines()
    {
        $params = new CsvImportParamsDto($this->fileHandler, 1, 1);

        $this->fileHandler
            ->expects(self::once())
            ->method('readFromCsv')
            ->with($params->getDelimiter())
            ->willReturn([]);

        $this->clientService
            ->expects(self::never())
            ->method('create');

        $this->categoryService
            ->expects(self::never())
            ->method('create');

        $this->accountService
            ->expects(self::never())
            ->method('create');

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('No lines read from the file');

        $this->csvImport->doImport($params);
    }


    /**
     * @throws ImportException
     * @throws FileException
     */
    public function testDoImportWithEmptyClient()
    {
        $params = new CsvImportParamsDto($this->fileHandler, 1, 1);
        $accounts = static function () {
            yield ['Account_name', '', 'Category_name', 'a_url', 'a_login', 'a_password', 'a_note'];
            yield ['Account_name', 'Client_name', 'Category_name', 'a_url', 'a_login', 'a_password', 'a_note'];
        };

        $this->fileHandler
            ->expects(self::once())
            ->method('readFromCsv')
            ->with($params->getDelimiter())
            ->willReturnCallback($accounts);

        $this->clientService
            ->expects(self::once())
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::once())
            ->method('create')
            ->with(
                new Callback(static function (Client $client) {
                    return $client->getName() === 'Client_name';
                })
            )
            ->willReturn(100);

        $this->categoryService
            ->expects(self::once())
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->categoryService
            ->expects(self::once())
            ->method('create')
            ->with(
                new Callback(static function (Category $category) {
                    return $category->getName() === 'Category_name';
                })
            )
            ->willReturn(200);

        $this->accountService
            ->expects(self::once())
            ->method('create')
            ->with(
                new Callback(static function (AccountCreateDto $dto) {
                    return $dto->name === 'Account_name'
                           && $dto->login === 'a_login'
                           && $dto->clientId === 100
                           && $dto->categoryId === 200
                           && $dto->pass === 'a_password'
                           && $dto->notes === 'a_note'
                           && $dto->url === 'a_url';
                })
            );

        $this->csvImport->doImport($params);
    }

    /**
     * @throws ImportException
     * @throws FileException
     */
    public function testDoImportWithEmptyCategory()
    {
        $params = new CsvImportParamsDto($this->fileHandler, 1, 1);
        $accounts = static function () {
            yield ['Account_name', 'Client_name', '', 'a_url', 'a_login', 'a_password', 'a_note'];
            yield ['Account_name', 'Client_name', 'Category_name', 'a_url', 'a_login', 'a_password', 'a_note'];
        };

        $this->fileHandler
            ->expects(self::once())
            ->method('readFromCsv')
            ->with($params->getDelimiter())
            ->willReturnCallback($accounts);

        $this->clientService
            ->expects(self::once())
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->clientService
            ->expects(self::once())
            ->method('create')
            ->with(
                new Callback(static function (Client $client) {
                    return $client->getName() === 'Client_name';
                })
            )
            ->willReturn(100);

        $this->categoryService
            ->expects(self::once())
            ->method('getByName')
            ->willThrowException(NoSuchItemException::error('test'));

        $this->categoryService
            ->expects(self::once())
            ->method('create')
            ->with(
                new Callback(static function (Category $category) {
                    return $category->getName() === 'Category_name';
                })
            )
            ->willReturn(200);

        $this->accountService
            ->expects(self::once())
            ->method('create')
            ->with(
                new Callback(static function (AccountCreateDto $dto) {
                    return $dto->name === 'Account_name'
                           && $dto->login === 'a_login'
                           && $dto->clientId === 100
                           && $dto->categoryId === 200
                           && $dto->pass === 'a_password'
                           && $dto->notes === 'a_note'
                           && $dto->url === 'a_url';
                })
            );

        $this->csvImport->doImport($params);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->accountService = $this->createMock(AccountService::class);
        $this->categoryService = $this->createMock(CategoryService::class);
        $this->clientService = $this->createMock(ClientService::class);

        $this->accountPresetService = $this->createStub(AccountPresetService::class);

        // The lifetime clamp runs on import. By default it changes nothing; a test that cares sets
        // $clampTo. One stub rather than a per-test override, because the first stub registered is
        // the one that answers — a later re-stub of the same method silently does nothing.
        $this->accountPresetService
            ->method('checkPasswordExpiry')
            ->willReturnCallback(
                fn(AccountCreateDto $dto): AccountCreateDto => $this->clampTo === null
                    ? $dto
                    : $dto->mutate(['passDateChange' => $this->clampTo])
            );

        $importHelper = new ImportHelper(
            $this->accountService,
            $this->categoryService,
            $this->clientService,
            $this->createStub(TagService::class),
            $this->createStub(ConfigService::class),
            $this->accountPresetService
        );

        $crypt = $this->createStub(CryptInterface::class);
        $this->fileHandler = $this->createMock(FileHandlerInterface::class);

        $this->csvImport = new CsvImport($this->application, $importHelper, $crypt, $this->fileHandler);
    }

    /**
     * An account without a name is called after its address or its login.
     *
     * @throws ImportException
     * @throws FileException
     */
    #[TestWith(['a_url', 'a_login', 'a_url'])]
    #[TestWith(['', 'a_login', 'a_login'])]
    #[TestWith(['', '', '-'])]
    public function testDoImportNamesTheAccountsThatHaveNoName(string $url, string $login, string $name)
    {
        $params = new CsvImportParamsDto($this->fileHandler, 1, 1);

        $this->fileHandler
            ->method('readFromCsv')
            ->willReturnCallback(static function () use ($url, $login) {
                yield ['', 'Client_name', 'Category_name', $url, $login, 'a_password', 'a_note'];
            });

        $this->clientService->method('getByName')->willReturn(new Client(['id' => 1]));
        $this->categoryService->method('getByName')->willReturn(new Category(['id' => 2]));
        $this->accountService
            ->expects(self::once())
            ->method('create')
            ->with(new Callback(static fn(AccountCreateDto $dto) => $dto->name === $name))
            ->willReturn(1);

        $this->csvImport->doImport($params);
    }

    /**
     * Excel writes the file with the encoding of the computer.
     *
     * @throws FileException
     * @throws ImportException
     */
    public function testAnotherEncodingIsToldAsSuch()
    {
        $this->fileHandler
            ->method('readFromCsv')
            ->willReturnCallback(static fn() => yield ["Caf\xe9", 'a', 'a', 'a', 'a', 'a', 'a']);

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Encoding error');

        $this->csvImport->doImport(new CsvImportParamsDto($this->fileHandler, 1, 1));
    }
}
