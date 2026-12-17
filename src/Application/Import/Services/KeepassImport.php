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

use CallbackFilterIterator;
use DOMElement;
use DOMXPath;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Account\Dtos\AccountCreateDto;
use SP\Domain\Category\Models\Category;
use SP\Domain\Client\Models\Client;
use SP\Domain\Common\Providers\Filter;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Import\Services\ImportException;
use SP\Domain\Import\Dtos\ImportParamsDto;
use SP\Application\Import\Ports\ItemsImportService;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SplObjectStorage;

use function SP\__u;
use function SP\processException;

/**
 * Class KeepassImport
 */
final class KeepassImport extends XmlImportBase implements ItemsImportService
{
    /**
     * @var array<string, SplObjectStorage<AccountCreateDto, null>>
     */
    private array $entries = [];

    /**
     * Start the import from KeePass
     *
     * @param ImportParamsDto $importParams
     * @return ItemsImportService
     * @throws SPException
     */
    public function doImport(ImportParamsDto $importParams): ItemsImportService
    {
        $this->eventDispatcher->notify(new Event('run.import.keepass', $this, EventMessage::build()->addDescription(__u('KeePass XML Import'))));

        $this->process($importParams);

        return $this;
    }

    /**
     * Get the groups and process the KeePass entries.
     *
     * @throws SPException
     */
    private function process(ImportParamsDto $importParamsDto): void
    {
        $clientId = $this->addClient(new Client(['name' => 'KeePass']));

        $this->eventDispatcher->notify(new Event('run.import.keepass.process.client', $this, EventMessage::build()->addDetail(__u('Client added'), 'KeePass')));

        $this->getGroups();
        $this->getEntries();

        foreach ($this->entries as $groupName => $accounts) {
            // A group called "2024" comes back from the array as a number.
            $this->processAccounts($accounts, $clientId, $importParamsDto, (string)$groupName);
        }
    }


    /**
     * @throws DuplicatedItemException
     * @throws SPException
     */
    private function getGroups(): void
    {
        $tags = (new DOMXPath($this->document))->query('/KeePassFile/Root//Group/Name');

        $nodesList = new CallbackFilterIterator(
            $tags->getIterator(),
            static fn(DOMElement $node) => $node->nodeType === XML_ELEMENT_NODE
        );

        /** @var DOMElement $tag */
        foreach ($nodesList as $tag) {
            $groupName = Filter::getString($tag->nodeValue ?? '');

            // There is no category to make from a group without a name.
            if ($groupName === '') {
                continue;
            }

            $this->setItem($groupName);
        }
    }

    /**
     * @throws DuplicatedItemException
     * @throws SPException
     */
    private function setItem(string $groupName): void
    {
        if (!isset($this->entries[$groupName])) {
            $this->addCategory(new Category(['name' => $groupName, 'description' => 'KeePass']));

            $this->eventDispatcher->notify(new Event('run.import.keepass.process.category', $this, EventMessage::build()->addDetail(__u('Category imported'), $groupName)));

            $this->entries[$groupName] = new SplObjectStorage();
        }
    }

    /**
     * Gets the entries found
     */
    private function getEntries(): void
    {
        $DOMXPath = new DOMXPath($this->document);
        $entries = $DOMXPath->query('/KeePassFile/Root/Group//Entry[not(parent::History)]');

        $nodesList = new CallbackFilterIterator(
            $entries->getIterator(),
            static fn(DOMElement $node) => $node->nodeType === XML_ELEMENT_NODE
        );

        /** @var DOMElement $entry */
        foreach ($nodesList as $entry) {
            $path = $entry->getNodePath();
            $entryData = [];

            /** @var DOMElement $string */
            foreach ($DOMXPath->query($path . '/String') as $string) {
                // A <String> missing its <Key>/<Value> pair yields null from item(): without a
                // key there is nothing to index the field by, so drop it.
                $key = $string->childNodes->item(0)?->nodeValue;

                if ($key === null) {
                    continue;
                }

                $entryData[$key] = $string->childNodes->item(1)?->nodeValue;
            }

            // The same text the category was made from. With the name as it is in the file, a space at
            // its end was enough for the entries of the group to be left out without a word. The ones
            // in a group without a name go with the client's.
            $groupName = Filter::getString($DOMXPath->query($path . '/../Name')->item(0)->nodeValue ?? '');
            $groupName = $groupName !== '' ? $groupName : 'KeePass';

            $this->setItem($groupName);
            $this->getEntryFor($groupName)?->offsetSet($this->mapEntryToAccount($entryData, $groupName));
        }
    }

    /**
     * @return SplObjectStorage<AccountCreateDto, null>|null
     */
    private function getEntryFor(string $groupName): ?SplObjectStorage
    {
        if (array_key_exists($groupName, $this->entries)) {
            return $this->entries[$groupName];
        }

        return null;
    }

    /**
     * @param array<string, string|null> $entry
     */
    private function mapEntryToAccount(array $entry, string $groupName): AccountCreateDto
    {
        return new AccountCreateDto(
            name:       Filter::getString($entry['Title'] ?? ''),
            login:      Filter::getString($entry['UserName'] ?? ''),
            categoryId: $this->getOrSetCache(self::ITEM_CATEGORY, $groupName),
            pass:       $entry['Password'] ?? '',
            url:        Filter::getString($entry['URL'] ?? ''),
            notes:      Filter::getString($entry['Notes'] ?? '')
        );
    }

    /**
     * @param SplObjectStorage<AccountCreateDto, null> $accounts
     * @param int $clientId
     * @param ImportParamsDto $importParamsDto
     * @param string $groupName
     * @return void
     */
    private function processAccounts(
        SplObjectStorage $accounts,
        int              $clientId,
        ImportParamsDto  $importParamsDto,
        string           $groupName
    ): void {
        foreach ($accounts as $account) {
            try {
                $this->addAccount($account->mutate(['clientId' => $clientId]), $importParamsDto);

                $this->eventDispatcher->notify(new Event(
                    'run.import.keepass.process.account',
                    $this,
                    EventMessage::build()
                            ->addDetail(__u('Account imported'), $account->name)
                                    ->addDetail(__u('Category'), $groupName)
                ));
            } catch (SPException $e) {
                // An account that cannot be written aborts the import. Account::create() runs in its
                // own transaction, which joins the import's: when it fails it rolls back *the whole
                // import so far*. Carrying on from there committed every later row on its own,
                // against client and category ids the cache still held from the rolled-back part,
                // and reported success with a count that included the rows that were gone. The
                // import is all or nothing, and this is what makes it so.
                processException($e);

                $this->eventDispatcher->notify(new Event('exception', $e));

                throw ImportException::from($e);
            }
        }
    }
}
