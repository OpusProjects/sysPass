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

namespace SP\Domain\Upgrade\Services;

use Exception;
use SP\Application\Application;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Common\Attributes\UpgradeVersion;
use SP\Domain\Common\Services\Service;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\Upgrade\Ports\UpgradeHandlerService;
use SP\Domain\Database\Ports\DatabaseFileFactory;
use SP\Domain\File\FileSystem;

use function SP\__;
use function SP\__u;
use function SP\logger;
use function SP\processException;

/**
 * Class UpgradeDatabase
 *
 * One attribute per version, each naming the SQL file that brings the schema — or, for
 * 400.24240101, the stored text — up to it. They are applied in order, and each one records itself
 * as the database version once it has run, so an interrupted upgrade resumes rather than repeats.
 */
#[UpgradeVersion('400.24210101')]
#[UpgradeVersion('400.24240101')]
#[UpgradeVersion('400.26112001')]
#[UpgradeVersion('400.26112101')]
#[UpgradeVersion('400.26121701')]
#[UpgradeVersion('400.26121702')]
#[UpgradeVersion('400.26121703')]
#[UpgradeVersion('400.26121704')]
final class UpgradeDatabase extends Service implements UpgradeHandlerService
{
    public function __construct(
        Application                            $application,
        private readonly DatabaseInterface     $database,
        private readonly DatabaseFileFactory   $databaseFileFactory,
        private readonly string                $sqlPath
    ) {
        parent::__construct($application);
    }

    /**
     * @throws UpgradeException
     */
    public function apply(string $version, ConfigDataInterface $configData): bool
    {
        $count = 0;

        foreach ($this->getQueriesFromFile($version) as $query) {
            $count++;

            $this->eventDispatcher->notify(new Event('upgrade.db.process', $this, EventMessage::build()->addDetail(__u('Version'), $version)));

            try {
                $this->database->runQueryRaw($query);
            } catch (Exception $e) {
                processException($e);

                logger('SQL: ' . $query);

                $this->eventDispatcher->notify(new Event(
                    'exception',
                    $this,
                    EventMessage::build()
                            ->addDescription(__u('Error while updating the database'))
                            ->addDetail('ERROR', sprintf('%s (%s)', $e->getMessage(), $e->getCode()))
                ));

                throw UpgradeException::error(__u('Error while updating the database'));
            }
        }

        if ($count === 0) {
            logger(__('Update file does not contain data'), 'ERROR');

            throw UpgradeException::error(__u('Update file does not contain data'), $version);
        }

        $configData->setDatabaseVersion($version);

        $this->eventDispatcher->notify(new Event(
            'upgrade.db.process',
            $this,
            EventMessage::build()->addDescription(__u('Database updating was completed successfully.'))
        ));

        return true;
    }

    /**
     * @return iterable<string>
     * @throws UpgradeException
     */
    private function getQueriesFromFile(string $version): iterable
    {
        $filename = FileSystem::buildPath($this->sqlPath, str_replace('.', '', $version) . '.sql');

        try {
            return $this->databaseFileFactory->fromPath($filename)->parse('$$');
        } catch (Exception $e) {
            processException($e);

            throw UpgradeException::error($e->getMessage());
        }
    }
}
