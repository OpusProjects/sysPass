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

namespace SP\Tests\Unit\Application\Export\Services;

use PDO;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use SP\Domain\Core\Bootstrap\Path;
use SP\Domain\Core\Exceptions\ContextException;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\AppInfoInterface;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Application\Export\Ports\BackupHandlersFactory;
use SP\Application\Export\Services\BackupFile;
use SP\Domain\Export\Dtos\BackupHandlers;
use SP\Domain\File\Ports\ArchiveHandlerInterface;
use SP\Domain\File\FileSystem;
use SP\Domain\File\Ports\FileHandlerInterface;
use SP\Domain\Database\Ports\DatabaseUtilService;
use SP\Domain\Database\Ports\QueryDataInterface;
use SP\Domain\Common\Dtos\QueryResult;
use SP\Domain\Core\Exceptions\FileException;
use SP\Tests\Support\UnitaryTestCase;
use stdClass;

/**
 * Class FileBackupServiceTest
 *
 */
#[Group('unitary')]
#[AllowMockObjectsWithoutExpectations]
class FileBackupServiceTest extends UnitaryTestCase
{
    private BackupFile                         $fileBackupService;
    private DatabaseInterface|MockObject       $database;
    private MockObject|FileHandlerInterface    $dbFileHandler;
    private ArchiveHandlerInterface|MockObject $dbArchiveHandler;
    private ArchiveHandlerInterface|MockObject $appArchiveHandler;
    private BackupHandlersFactory|MockObject   $backupHandlersFactory;
    private ?string                            $builtPath = null;

    /**
     * @throws ServiceException
     * @throws Exception
     */
    public function testDoBackup(): void
    {
        $this->config->getConfigData()->setDbName('a_db');

        $tablesCount = count(DatabaseUtilService::TABLES) + count(DatabaseUtilService::VIEWS);
        $tablesType = ['table', 'view'];

        $queryResults = array_map(
            fn($i) => $this->buildCreateResult($tablesType[$i % 2]),
            range(0, $tablesCount)
        );

        $this->database
            ->expects(self::exactly($tablesCount))
            ->method('runQuery')
            ->with(
                new Callback(static function (QueryDataInterface $queryData) {
                    return preg_match('/^SHOW CREATE TABLE \w+$/', $queryData->getQuery()->getStatement()) === 1;
                })
            )
            ->willReturn(...$queryResults);

        $rows = static function () {
            yield ['a', 1, false];
            yield ['b', 2, true];
        };

        $this->database
            ->expects(self::exactly($tablesCount - 2))
            ->method('doFetchWithOptions')
            ->with(
                new Callback(static function (QueryDataInterface $queryData) {
                    return preg_match('/^SELECT \* FROM `\w+`$/', $queryData->getQuery()->getStatement()) === 1;
                }),
                [PDO::ATTR_CURSOR => PDO::CURSOR_SCROLL],
                PDO::FETCH_NUM,
                false
            )
            ->willReturnCallback($rows);

        // header + one create statement per table/view + 2 rows per table + footer
        $this->dbFileHandler
            ->expects($this->exactly(1 + $tablesCount + count(DatabaseUtilService::TABLES) * 2 + 1))
            ->method('write');

        $this->dbFileHandler
            ->expects($this->once())
            ->method('delete');

        $file = self::$faker->colorName();

        $this->dbFileHandler
            ->expects($this->once())
            ->method('getFile')
            ->willReturn($file);

        $this->dbArchiveHandler
            ->expects($this->once())
            ->method('compressFile')
            ->with($file);

        $this->appArchiveHandler
            ->expects($this->once())
            ->method('compressDirectory')
            ->with(APP_PATH, BackupFile::BACKUP_INCLUDE_REGEX);

        $this->fileBackupService->doBackup(TMP_PATH, APP_PATH);

        // The output handlers were built for the requested path — this is the
        // guarantee that --path is honored rather than ignored
        $this->assertSame(TMP_PATH, $this->builtPath);
    }

    /**
     * Text that looks like a number is dumped as text.
     *
     * The dump used to write any value is_numeric() accepted as a bare literal, and a bare literal
     * is a number to MySQL — so restoring a login of `0123`, an account named `0800` or a note of
     * `1e5` stored `123`, `800` and `100000` in their place, and ` 7` lost its space. Only what PDO
     * hands back as a number — an integer or float column — is written bare now.
     *
     * @throws ServiceException
     * @throws Exception
     */
    public function testTextThatLooksLikeANumberIsDumpedAsText(): void
    {
        $this->config->getConfigData()->setDbName('a_db');

        $this->database->method('runQuery')->willReturnCallback(
            fn() => $this->buildCreateResult('table')
        );
        $this->database->method('doFetchWithOptions')->willReturnCallback(static function () {
            yield ['0123', 5, '1e5', ' 7', 2.5, null];
        });

        $databaseUtil = $this->createStub(DatabaseUtilService::class);
        $databaseUtil->method('escape')->willReturnCallback(static fn(string $value) => "'" . $value . "'");

        $written = [];

        $this->dbFileHandler->method('write')->willReturnCallback(
            function (string $data) use (&$written) {
                $written[] = $data;

                return $this->dbFileHandler;
            }
        );

        $backup = new BackupFile(
            $this->application,
            $this->database,
            $databaseUtil,
            new \SP\Infrastructure\Database\QueryDataFactory(),
            $this->backupHandlersFactory
        );

        $backup->doBackup(TMP_PATH, APP_PATH);

        $table = DatabaseUtilService::TABLES[0];

        self::assertContains(
            sprintf("INSERT INTO `%s` VALUES('0123',5,'1e5',' 7',2.5,NULL);", $table) . PHP_EOL,
            $written
        );
    }

    private function buildCreateResult(string $type): QueryResult
    {
        $data = new stdClass();

        switch ($type) {
            case 'table':
                $data->{'Create Table'} = 'CREATE TABLE';
                break;
            case 'view':
                $data->{'Create View'} = 'CREATE VIEW';
                break;
        }

        return new QueryResult([$data]);
    }

    /**
     * @throws ServiceException
     * @throws Exception
     */
    public function testDoBackupWithException(): void
    {
        $this->config->getConfigData()->setDbName('a_db');

        $this->dbFileHandler
            ->method('write')
            ->willThrowException(FileException::error('Filexception'));

        $exception = new ServiceException(
            'Error while doing the backup',
            SPException::ERROR,
            'Please check out the event log for more details',
            0,
            new FileException('Filexception')
        );

        $this->expectException(ServiceException::class);
        $this->expectExceptionObject($exception);

        $this->fileBackupService->doBackup($this->pathsContext[Path::TMP], $this->pathsContext[Path::APP]);
    }

    /**
     * A backup that fails part-way must leave the previous one where it was. The old archives used
     * to be deleted before the new ones were written, so an unreadable table or a directory that
     * could not be archived took the last backup with it and left the installation with none.
     *
     * A real directory, not the harness's virtual one: the cleanup uses glob(), which does not see
     * a stream wrapper, so against vfs this would pass without proving anything.
     *
     * @throws Exception
     */
    public function testAFailedBackupLeavesThePreviousOneInPlace(): void
    {
        $this->config->getConfigData()->setDbName('a_db');

        $directory = FileSystem::buildPath(
            sys_get_temp_dir(),
            'syspass-backup-ordering-' . bin2hex(random_bytes(6))
        );
        mkdir($directory);

        $previous = FileSystem::buildPath($directory, AppInfoInterface::APP_NAME . '_db-previous.tar.gz');
        file_put_contents($previous, 'the last good backup');

        $this->dbFileHandler
            ->method('write')
            ->willThrowException(FileException::error('Filexception'));

        try {
            $this->fileBackupService->doBackup($directory, $this->pathsContext[Path::APP]);
            self::fail('the backup was expected to fail');
        } catch (ServiceException) {
            // What survives it is the point.
        }

        self::assertFileExists($previous, 'a failed backup must not take the last good one with it');

        unlink($previous);
        rmdir($directory);
    }

    /**
     * @throws Exception
     * @throws ContextException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->database = $this->createMock(DatabaseInterface::class);
        $this->dbFileHandler = $this->createMock(FileHandlerInterface::class);
        $this->dbArchiveHandler = $this->createMock(ArchiveHandlerInterface::class);
        $this->appArchiveHandler = $this->createMock(ArchiveHandlerInterface::class);
        $this->backupHandlersFactory = $this->createMock(BackupHandlersFactory::class);

        // The factory yields the mock handlers; capture the path it was built
        // for so a test can assert --path is honored
        $this->backupHandlersFactory
            ->method('build')
            ->willReturnCallback(function (string $path) {
                $this->builtPath = $path;

                return new BackupHandlers(
                    $this->dbFileHandler,
                    $this->dbArchiveHandler,
                    $this->appArchiveHandler
                );
            });

        $this->fileBackupService = new BackupFile(
            $this->application,
            $this->database,
            $this->createStub(DatabaseUtilService::class),
            new \SP\Infrastructure\Database\QueryDataFactory(),
            $this->backupHandlersFactory
        );
    }

    /**
     * A view is dropped as a view. Dropped as a table it stays, and creating it again stops the
     * restore of the backup half way.
     */
    public function testViewsAreDroppedAsViews()
    {
        $this->config->getConfigData()->setDbName('a_db');
        $this->database->method('runQuery')->willReturn($this->buildCreateResult('view'));

        $written = '';
        $this->dbFileHandler->method('write')->willReturnCallback(
            function (string $data) use (&$written) {
                $written .= $data;

                return $this->dbFileHandler;
            }
        );

        $this->fileBackupService->doBackup(TMP_PATH, APP_ROOT);

        foreach (DatabaseUtilService::VIEWS as $view) {
            self::assertStringContainsString(sprintf('DROP VIEW IF EXISTS `%s`;', $view), $written);
            self::assertStringNotContainsString(sprintf('DROP TABLE IF EXISTS `%s`;', $view), $written);
        }
    }
}
