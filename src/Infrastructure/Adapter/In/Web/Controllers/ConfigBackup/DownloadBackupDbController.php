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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\ConfigBackup;

use SP\Infrastructure\Http\Ports\ResponseService;
use SP\Application\Application;
use SP\Domain\Core\Bootstrap\Path;
use SP\Domain\Core\Bootstrap\PathsContext;
use SP\Infrastructure\Context\Session;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseStatus;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Exceptions\SessionTimeout;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Export\Dtos\BackupFile;
use SP\Domain\Export\Dtos\BackupType;
use SP\Domain\Core\Exceptions\FileException;
use SP\Infrastructure\File\FileHandler;
use SP\Infrastructure\Adapter\In\Web\Controllers\SimpleControllerBase;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\SimpleControllerHelper;

use function SP\__;
use function SP\__u;

/**
 * Class ConfigBackupController
 *
 * @package SP\Infrastructure\Adapter\In\Web\Controllers
 */
final class DownloadBackupDbController extends SimpleControllerBase
{
    public function __construct(
        Application                   $application,
        SimpleControllerHelper        $simpleControllerHelper,
        private readonly PathsContext $pathsContext
    ) {
        parent::__construct($application, $simpleControllerHelper);
    }

    /**
     * @return ActionResponse
     * @throws FileException
     */
    #[Action(ResponseType::CALLBACK)]
    public function downloadBackupDbAction(): ActionResponse
    {
        if ($this->configData->isDemoEnabled()) {
            return ActionResponse::warning(__('Ey, this is a DEMO!!'));
        }

        $backupHash = $this->configData->getBackupHash();
        if ($backupHash === null) {
            return ActionResponse::error(__u('No backup available'));
        }

        $filePath = new BackupFile(
            BackupType::db,
            $backupHash,
            $this->pathsContext[Path::BACKUP],
            'gz'
        );

        // A hash with no file behind it — the backup was removed, or failed after recording it —
        // used to reach FileHandler and come back as a 500 naming the server's backup path.
        if (!is_file((string)$filePath)) {
            return ActionResponse::error(__u('No backup available'));
        }

        Session::close();

        $file = new FileHandler((string)$filePath);

        $this->eventDispatcher->notify(new Event(
            'download.backupDbFile',
            $this,
            EventMessage::build(__u('File downloaded'))
                            ->addDetail(__u('File'), str_replace(APP_ROOT, '', $file->getFile()))
        ));

        return new ActionResponse(
            ResponseStatus::OK,
            function (ResponseService $response) use ($file) {
                $response->header('Cache-Control', 'max-age=60, must-revalidate')
                         ->header('Content-length', (string)$file->getFileSize())
                         ->header('Content-type', $file->getFileType())
                         ->header('Content-Description', ' sysPass file')
                         ->header('Content-transfer-encoding', 'chunked')
                         ->header('Content-Disposition', 'attachment; filename="' . basename($file->getFile()) . '"')
                         ->send();

                $file->readChunked();
            }
        );
    }

    /**
     * initialize
     *
     * @throws SPException
     * @throws SessionTimeout
     */
    protected function initialize(): void
    {
        $this->checks();
        $this->checkAccess(AclActionsInterface::CONFIG_BACKUP);
    }
}
