<?php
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

namespace SP\Infrastructure\Adapter\In\Api\Controllers\Config;

use SP\Application\Config\Ports\ConfigFileService;
use SP\Domain\Export\Dtos\BackupFile;
use SP\Infrastructure\Bootstrap\Router;
use SP\Application\Application;
use SP\Domain\Core\Bootstrap\Path;
use SP\Domain\Core\Bootstrap\PathsContext;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Api\Dtos\ApiResponse;
use SP\Application\Api\Ports\ApiService;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Exceptions\InvalidClassException;
use SP\Domain\Export\Dtos\BackupFiles;
use SP\Application\Export\Ports\BackupFileService;
use SP\Infrastructure\Adapter\In\Api\Controllers\ControllerBase;
use SP\Infrastructure\Adapter\In\Api\Controllers\Help\ConfigHelp;

use function SP\__;
use function SP\__u;

/**
 * Class BackupController
 *
 * @package SP\Infrastructure\Adapter\In\Api\Controllers
 */
final class BackupController extends ControllerBase
{
    private readonly ConfigFileService $config;

    /**
     * @throws InvalidClassException
     */
    public function __construct(
        Application                        $application,
        Router                              $router,
        ApiService                         $apiService,
        AclInterface                       $acl,
        private readonly BackupFileService $fileBackupService,
        private readonly BackupFiles  $backupFiles,
        private readonly PathsContext $pathsContext
    ) {
        parent::__construct($application, $router, $apiService, $acl);

        $this->config = $application->getConfig();
        $this->apiService->setHelpClass(ConfigHelp::class);
    }

    /**
     * backupAction
     */
    public function backupAction(): ApiResponse
    {
        $this->setupApi(AclActionsInterface::CONFIG_BACKUP_RUN);

        $this->denyOnDemo();

        $path = $this->apiService->getParamString('path', false, $this->pathsContext[Path::BACKUP]);

        $this->fileBackupService->doBackup($path, $this->pathsContext[Path::APP]);

        $this->eventDispatcher->notify(new Event(
            'run.backup.end',
            $this,
            EventMessage::build()
                    ->addDescription(__u('Application and database backup completed successfully'))
                    ->addDetail(__u('Path'), $path)
        ));

        return ApiResponse::makeSuccess($this->buildBackupFiles($path), __('Backup process finished'));
    }

    /**
     * @param string|null $path
     *
     * @return array{files: array{app: string, db: string}}
     */
    private function buildBackupFiles(?string $path): array
    {
        // Named with the hash of the run that has just ended, and by what is on disk: the archive
        // ends up compressed, under another extension.
        $hash = $this->config->getConfigData()->getBackupHash() ?? '';

        return [
            'files' => [
                'app' => self::archiveOf($this->backupFiles->withPath($path)->withHash($hash)->getAppBackupFile()),
                'db' => self::archiveOf($this->backupFiles->withPath($path)->withHash($hash)->getDbBackupFile()),
            ],
        ];
    }

    /**
     * The path of the archive a backup left for the given file
     */
    private static function archiveOf(BackupFile $backupFile): string
    {
        $name = (string)$backupFile;
        $found = glob(substr($name, 0, (int)strrpos($name, '.')) . '.*') ?: [];

        return $found[0] ?? $name;
    }
}
