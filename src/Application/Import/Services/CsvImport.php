<?php

declare(strict_types=1);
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

namespace SP\Application\Import\Services;

use SP\Domain\Import\Services\ImportException;

use Exception;
use SP\Application\Application;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Account\Dtos\AccountCreateDto;
use SP\Domain\Category\Models\Category;
use SP\Domain\Client\Models\Client;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\File\Ports\FileHandlerInterface;
use SP\Domain\Import\Dtos\ImportParamsDto;
use SP\Application\Import\Ports\ImportHelperInterface;
use SP\Application\Import\Ports\ItemsImportService;
use SP\Domain\Core\Exceptions\FileException;

use function SP\__;
use function SP\__u;
use function SP\processException;

/**
 * Class CsvImport
 */
final class CsvImport extends ImportBase implements ItemsImportService
{
    private const NUM_FIELDS = 7;

    public function __construct(
        Application                           $application,
        ImportHelperInterface $importHelper,
        CryptInterface                        $crypt,
        private readonly FileHandlerInterface $fileHandler
    ) {
        parent::__construct($application, $importHelper, $crypt);
    }

    /**
     * Import the data from a CSV file
     *
     * @param ImportParamsDto $importParams
     * @return ItemsImportService
     * @throws FileException
     * @throws ImportException
     */
    public function doImport(ImportParamsDto $importParams): ItemsImportService
    {
        $this->eventDispatcher->notify(new Event(
            'run.import.csv',
            $this,
            EventMessage::build()
                            ->addDescription(sprintf(__('Detected format: %s'), 'CSV'))
        ));

        $this->processAccounts($importParams);

        return $this;
    }

    /**
     * @throws ImportException
     * @throws FileException
     */
    private function processAccounts(ImportParamsDto $importParamsDto): void
    {
        $line = 0;

        foreach ($this->fileHandler->readFromCsv($importParamsDto->getDelimiter()) as $fields) {
            $line++;
            $numfields = count($fields);

            // A trailing newline at the end of the file (virtually every editor and
            // Excel write one) makes SplFileObject::fgetcsv() yield one phantom final
            // row holding a single null/empty field. It isn't a data row, so skip it
            // instead of aborting the whole import over it. $line still counts it so
            // that line numbers reported for any real errors stay accurate.
            if ($numfields === 1 && ($fields[0] === null || $fields[0] === '')) {
                continue;
            }

            // Said here and for the line, or it is the database who refuses it, with no clue
            if (!mb_check_encoding(implode('', $fields), 'UTF-8')) {
                throw ImportException::error(
                    __u('Encoding error'),
                    sprintf(__('Please, check the CSV file format in line %s'), $line . ' (UTF-8)')
                );
            }

            if ($numfields !== self::NUM_FIELDS) {
                throw ImportException::error(
                    sprintf(__('Wrong number of fields (%d)'), $numfields),
                    sprintf(__('Please, check the CSV file format in line %s'), $line)
                );
            }

            [
                $accountName,
                $clientName,
                $categoryName,
                $url,
                $login,
                $password,
                $notes,
            ] = $fields;

            try {
                if (empty($clientName) || empty($categoryName)) {
                    throw ImportException::error('Either client or category name not set');
                }

                $clientId = $this->addClient(new Client(['name' => $clientName]));
                $categoryId = $this->addCategory(new Category(['name' => $categoryName]));

                $accountCreateDto = new AccountCreateDto(
                    clientId:   $clientId,
                    categoryId: $categoryId,
                    name:       $accountName,
                    login:      $login,
                    pass:       $password,
                    url:        $url,
                    notes:      $notes
                );

                $this->addAccount($accountCreateDto, $importParamsDto);

                $this->eventDispatcher->notify(new Event(
                    'run.import.csv.process.account',
                    $this,
                    EventMessage::build()
                                    ->addDetail(__u('Account imported'), $accountName)
                                    ->addDetail(__u('Client'), $clientName)
                ));
            } catch (ImportException $e) {
                // A row this importer refuses before writing anything (no client or category) is
                // skipped and recorded; nothing has touched the database for it.
                processException($e);

                $this->eventDispatcher->notify(new Event(
                    'exception',
                    $e,
                    EventMessage::build()
                                    ->addDetail(__u('Error while importing the account'), $accountName)
                                    ->addDetail(__u('Error while processing line'), $line)
                ));
            } catch (Exception $e) {
                // An account that cannot be written aborts the import. Account::create() runs in its
                // own transaction, which joins the import's: when it fails it rolls back *the whole
                // import so far*. Carrying on from there committed every later row on its own,
                // against client and category ids the cache still held from the rolled-back part,
                // and reported success with a count that included the rows that were gone. The
                // import is all or nothing, and this is what makes it so.
                throw ImportException::error(
                    $e->getMessage(),
                    sprintf(__('Error while processing line'). ' %d', $line),
                    $e->getCode(),
                    $e
                );
            }
        }

        if ($line === 0) {
            throw ImportException::warning(__('No lines read from the file'));
        }
    }
}
