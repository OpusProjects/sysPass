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

use SP\Application\Application;
use SP\Domain\Crypt\Hash;
use SP\Domain\Account\Dtos\AccountCreateDto;
use SP\Application\Account\Ports\AccountPresetService;
use SP\Application\Account\Ports\AccountService;
use SP\Domain\Category\Models\Category;
use SP\Domain\Category\Models\Category as CategoryModel;
use SP\Application\Category\Ports\CategoryService;
use SP\Domain\Client\Models\Client;
use SP\Application\Client\Ports\ClientService;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Application\Config\Ports\ConfigService;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\NoSuchPropertyException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Import\Dtos\ImportParamsDto;
use SP\Application\Import\Ports\ImportHelperInterface;
use SP\Application\Import\Ports\ImportService;
use SP\Domain\Tag\Models\Tag;
use SP\Application\Tag\Ports\TagService;
use SP\Domain\Core\Exceptions\DuplicatedItemException;
use SP\Domain\Core\Exceptions\NoSuchItemException;

use function SP\__u;

/**
 * Class ImportBase
 */
abstract class ImportBase extends Service implements ImportService
{
    protected const ITEM_CATEGORY         = 'category';
    protected const ITEM_CLIENT           = 'client';
    protected const ITEM_TAG              = 'tag';
    protected const ITEM_MASTER_PASS_HASH = 'masterpasshash';
    protected int                      $version = 0;
    protected int                      $counter = 0;
    protected readonly AccountService  $accountService;
    protected readonly AccountPresetService $accountPresetService;
    /** @var CategoryService<CategoryModel> */
    protected readonly CategoryService $categoryService;
    protected readonly ClientService   $clientService;
    protected readonly TagService      $tagService;
    protected readonly ConfigService   $configService;
    /** @var array<string, mixed> */
    private array                      $cache;

    public function __construct(
        Application                       $application,
        ImportHelperInterface $importHelper,
        protected readonly CryptInterface $crypt
    ) {
        parent::__construct($application);

        $this->accountService = $importHelper->getAccountService();
        $this->accountPresetService = $importHelper->getAccountPresetService();
        $this->categoryService = $importHelper->getCategoryService();
        $this->clientService = $importHelper->getClientService();
        $this->tagService = $importHelper->getTagService();
        $this->configService = $importHelper->getConfigService();
        $this->cache = [];
    }


    /**
     * @return int
     */
    public function getCounter(): int
    {
        return $this->counter;
    }

    /**
     * @throws ConstraintException
     * @throws ImportException
     * @throws NoSuchPropertyException
     * @throws QueryException
     * @throws SPException
     * @throws CryptException
     */
    final protected function addAccount(
        AccountCreateDto $accountCreateDto,
        ImportParamsDto  $importParams,
        bool             $useEncryption = false
    ): void {
        if (empty($accountCreateDto->categoryId)) {
            throw ImportException::error(__u('Category Id not set. Unable to import account.'));
        }

        if (empty($accountCreateDto->clientId)) {
            throw ImportException::error(__u('Client Id not set. Unable to import account.'));
        }

        $dto = $accountCreateDto->mutate(
            ['userId' => $importParams->getDefaultUser(), 'userGroupId' => $importParams->getDefaultGroup()]
        );

        // A name is required of every account, and an export with one that has none is not valid.
        // KeePass and CSV files do have entries without it, so they take the next thing that says
        // what they are.
        if (trim($dto->name ?? '') === '') {
            $dto = $dto->mutate([
                'name' => mb_substr(trim($dto->url ?? '') ?: trim($dto->login ?? '') ?: '-', 0, 100)
            ]);
        }

        // An encrypted account (non-empty key) MUST be decrypted before it is
        // stored: accountService->create() encrypts whatever pass it is given, so
        // handing it the still-encrypted blob would re-encrypt ciphertext as if it
        // were plaintext and permanently, silently corrupt the password. If it
        // can't be decrypted (no/invalid master password), abort loudly instead of
        // storing garbage. Plaintext accounts (empty key) are stored as-is.
        if ($useEncryption && !empty($accountCreateDto->key)) {
            $hasValidHash = $this->getOrSetCache(
                self::ITEM_MASTER_PASS_HASH,
                'current',
                fn() => $this->validateHash($importParams)
            );

            if ($hasValidHash !== true || empty($importParams->getMasterPassword())) {
                throw ImportException::error(
                    __u('A valid master password is required to import encrypted accounts.')
                );
            }

            if ($this->version < 210) {
                throw ImportException::error(__u('The file was exported with an old sysPass version (<= 2.10).'));
            }

            $pass = $this->crypt->decrypt(
                $accountCreateDto->pass ?? '',
                $accountCreateDto->key,
                $importParams->getMasterPassword()
            );

            $dto = $dto->mutate(['pass' => $pass, 'key' => '']);
        }

        // The password lifetime applies to an imported account too. Every other door that creates
        // one — the web form, the API's create and edit-pass — asks the preset service for this;
        // the importers went straight to AccountService::create(), which applies the permission
        // and privacy presets but has never applied the password ones. So a fixed policy saying
        // passwords expire after ninety days said nothing about the several thousand accounts
        // that arrived through a CSV.
        //
        // The lifetime clamp only. checkPasswordPreset(), which validates length and character
        // classes, is deliberately not applied here: an import is a migration of credentials that
        // already exist elsewhere, and refusing the ones that predate the policy would mean not
        // being able to migrate at all. The policy still bites when the account is next edited,
        // and the clamp is what makes that happen rather than waiting for someone to notice.
        $this->accountService->create($this->accountPresetService->checkPasswordExpiry($dto));
        $this->counter++;
    }

    final protected function getOrSetCache(string $type, int|string $key, ?callable $value = null): mixed
    {
        $hash = sha1($type . $key);

        if (isset($this->cache[$hash])) {
            return $this->cache[$hash];
        }

        if (null !== $value) {
            $this->cache[$hash] = $value();

            return $this->cache[$hash];
        }

        return null;
    }

    /**
     * @throws ServiceException
     */
    private function validateHash(ImportParamsDto $importParams): bool
    {
        if (!empty($importParams->getMasterPassword())) {
            try {
                return Hash::checkHashKey(
                    $importParams->getMasterPassword(),
                    $this->configService->getByParam('masterPwd')
                );
            } catch (NoSuchItemException) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws ConstraintException
     * @throws DuplicatedItemException
     * @throws QueryException
     * @throws SPException
     */
    protected function addCategory(Category $category): int
    {
        $key = $category->getId() ?? $category->getName() ?? '';

        return $this->getOrSetCache(
            self::ITEM_CATEGORY,
            $key,
            function () use ($category): int {
                try {
                    return $this->categoryService->getByName($category->getName() ?? '')?->getId();
                } catch (NoSuchItemException) {
                    return $this->categoryService->create($category);
                }
            }
        );
    }

    /**
     * @throws ConstraintException
     * @throws DuplicatedItemException
     * @throws SPException
     * @throws QueryException
     */
    protected function addClient(Client $client): int
    {
        $key = $client->getId() ?? $client->getName() ?? '';

        return $this->getOrSetCache(
            self::ITEM_CLIENT,
            $key,
            function () use ($client): int {
                try {
                    return $this->clientService->getByName($client->getName() ?? '')?->getId();
                } catch (NoSuchItemException) {
                    return $this->clientService->create($client);
                }
            }
        );
    }

    /**
     * @throws ConstraintException
     * @throws DuplicatedItemException
     * @throws QueryException
     */
    protected function addTag(Tag $tag): int
    {
        $key = $tag->getId() ?? $tag->getName() ?? '';

        return $this->getOrSetCache(
            self::ITEM_TAG,
            $key,
            function () use ($tag): int {
                try {
                    return $this->tagService->getByName($tag->getName() ?? '')?->getId();
                } catch (NoSuchItemException) {
                    return $this->tagService->create($tag);
                }
            }
        );
    }
}
