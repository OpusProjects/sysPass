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

namespace SP\Application\Account\Services;

use SP\Domain\Common\Providers\Surrogates;
use SP\Domain\Http\Code;
use Defuse\Crypto\Exception\CryptoException;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use SP\Application\Application;
use SP\Domain\Crypt\Vault;
use SP\Domain\Account\Dtos\PublicLinkKey;
use SP\Domain\Account\Models\PublicLink as PublicLinkModel;
use SP\Domain\Account\Models\PublicLinkList;
use SP\Application\Account\Ports\AccountService;
use SP\Domain\Core\Acl\AccountPermissionException;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Account\Ports\PublicLinkRepository;
use SP\Application\Account\Ports\PublicLinkService;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Application\Config\Ports\ConfigFileService;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Dtos\ItemSearchDto;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\Http\Providers\Uri;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Domain\Common\Dtos\QueryResult;

use function SP\__u;

/**
 * Class PublicLink
 */
final class PublicLink extends Service implements PublicLinkService
{
    /**
     * Link types
     */
    public const TYPE_ACCOUNT = 1;

    /**
     * @param PublicLinkRepository<PublicLinkModel> $publicLinkRepository
     */
    public function __construct(
        Application                           $application,
        private readonly PublicLinkRepository $publicLinkRepository,
        private readonly RequestService $request,
        private readonly AccountService       $accountService,
        private readonly CryptInterface       $crypt,
        private readonly AclInterface         $acl
    ) {
        parent::__construct($application);
    }

    /**
     * Returns an HTTP URL for given hash
     */
    public static function getLinkForHash(string $baseUrl, string $hash): string
    {
        return (new Uri($baseUrl))->addParam('r', 'account/viewLink/' . $hash)->getUri();
    }

    /**
     * Generate the hash for the link
     */
    public static function createLinkHash(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * @param ItemSearchDto $itemSearchData
     *
     * @return QueryResult<PublicLinkModel>
     */
    public function search(ItemSearchDto $itemSearchData): QueryResult
    {
        return $this->publicLinkRepository->search($itemSearchData);
    }

    /**
     * @throws CryptoException
     * @throws EnvironmentIsBrokenException
     * @throws ConstraintException
     * @throws QueryException
     * @throws SPException
     * @throws NoSuchItemException
     * @throws ServiceException
     */
    public function refresh(int $id): bool
    {
        $this->requireEnabled();
        // Refreshing re-seals the account's current password into the link under a new hash and
        // resets its views and expiry — it mints a working link exactly as create() does, so it
        // needs what create() needs. Without this, a profile allowed to manage links and not to
        // view passwords could revive an expired link another user had made, and read the
        // password through it.
        $this->requirePasswordPermission();

        $result = $this->publicLinkRepository->getById($id);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('Link not found'));
        }

        return $this->publicLinkRepository
            ->refresh($this->buildPublicLink(PublicLinkModel::buildFromSimpleModel($result->getData())));
    }

    /**
     * @param int $id
     *
     * @return PublicLinkList
     * @throws SPException
     * @throws NoSuchItemException
     */
    public function getById(int $id): PublicLinkList
    {
        $result = $this->publicLinkRepository->getById($id);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('Link not found'));
        }

        return PublicLinkList::buildFromSimpleModel($result->getData());
    }

    /**
     * @param PublicLinkModel $publicLink
     *
     * @return PublicLinkModel
     * @throws EnvironmentIsBrokenException
     * @throws ConstraintException
     * @throws CryptException
     * @throws QueryException
     * @throws ServiceException
     * @throws NoSuchItemException
     */
    private function buildPublicLink(PublicLinkModel $publicLink): PublicLinkModel
    {
        $key = $this->getPublicLinkKey();

        return $publicLink->mutate(
            [
                'hash' => $key->getHash(),
                'data' => $this->getSecuredLinkData($publicLink->getItemId(), $key),
                'dateExpire' => self::calcDateExpire($this->config),
                'maxCountViews' => $this->config->getConfigData()->getPublinksMaxViews(),
                // getUserId() casts a missing owner to 0 (never null), so `?:` — not `??` —
                // is needed to fall back to the session user; 0 is not a valid user id.
                'userId' => $publicLink->getUserId() ?: $this->context->getUserData()->id
            ]
        );
    }

    /**
     * @throws EnvironmentIsBrokenException
     */
    public function getPublicLinkKey(?string $hash = null): PublicLinkKey
    {
        return new PublicLinkKey($this->config->getConfigData()->getPasswordSalt() ?? '', $hash);
    }

    /**
     * Get an account's data and encrypt it for the link
     *
     * @param int $itemId
     * @param PublicLinkKey $key
     *
     * @return string
     * @throws ConstraintException
     * @throws CryptException
     * @throws QueryException
     * @throws ServiceException
     * @throws NoSuchItemException
     */
    private function getSecuredLinkData(int $itemId, PublicLinkKey $key): string
    {
        $account = $this->accountService->getDataForLink($itemId);
        $parentId = (int)$account['parentId'];
        $pass = $account['pass'];
        $passKey = $account['key'];

        // A linked account has the password of the one it is linked to, and its own is an old one. It
        // is read as any other, so the link cannot be made by somebody who may not see the parent.
        if ($parentId > 0) {
            $parent = $this->accountService->getPasswordForId($parentId);
            $pass = $parent->getPass();
            $passKey = $parent->getKey();
        }

        $properties = [
            'pass' => Surrogates::join(
                $this->crypt->decrypt(
                    $pass,
                    $passKey,
                    $this->getMasterKeyFromContext()
                )
            ),
            'key' => null,
        ];

        return Vault::factory($this->crypt)
            ->saveData(Serde::serialize($account->mutate($properties)), $key->getKey())
                    ->getSerialized();
    }

    /**
     * Refuse unless the signed-in user's profile may view account passwords.
     *
     * A public link *is* the account's password, handed to whoever holds the URL: creating one
     * decrypts it with the master key and seals it into the link's vault, and the creator can open
     * it like anybody else. So minting one needs what reading the password needs. Which accounts
     * is already settled — `getDataForLink()` reads through `AccountFilterUser`, as
     * `getPasswordForId()` does — but the profile's own view-password permission was asked only
     * where the password is shown directly, and the account view offers the link button on
     * exactly `isShowLink() && isShowViewPass()`. `PUBLICLINK_CREATE` (the "public links" profile
     * switch) says nothing about it, so a profile allowed to publish links and not to see
     * passwords could read every password it could list by linking it, and on the API — which
     * answers with the new hash — without even opening the account.
     *
     * @throws AccountPermissionException
     */
    private function requirePasswordPermission(): void
    {
        if (!$this->acl->checkUserAccess(AclActionsInterface::ACCOUNT_VIEW_PASS)) {
            throw new AccountPermissionException(type: SPException::ERROR);
        }
    }

    /**
     * Return the link's expiration time
     */
    public static function calcDateExpire(ConfigFileService $config): int
    {
        return time() + $config->getConfigData()->getPublinksMaxTime();
    }

    /**
     * @param int $id
     *
     * @return PublicLinkService
     * @throws ConstraintException
     * @throws QueryException
     */
    public function delete(int $id): PublicLinkService
    {
        // A delete that matched no row has removed nothing, and answering the caller with success
        // for it reports the removal of a link somebody else already deleted as done. Thirteen of
        // the fourteen services make this check; this repository was also the only one of fifteen
        // whose delete() answered `void`, so there was nothing here to check against.
        if ($this->publicLinkRepository->delete($id)->getAffectedNumRows() === 0) {
            throw new NoSuchItemException(__u('Link not found'));
        }

        return $this;
    }

    /**
     * Deletes all the items for given ids
     *
     * @param int[] $ids
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    public function deleteByIdBatch(array $ids): int
    {
        $count = $this->publicLinkRepository->deleteByIdBatch($ids);

        if ($count !== count($ids)) {
            throw new ServiceException(__u('Error while removing the links'), SPException::WARNING);
        }

        return $count;
    }

    /**
     * @throws SPException
     * @throws CryptoException
     * @throws ConstraintException
     * @throws QueryException
     */
    public function create(PublicLinkModel $publicLink): int
    {
        $this->requireEnabled();
        $this->requirePasswordPermission();

        return $this->publicLinkRepository->create($this->buildPublicLink($publicLink))->getLastId();
    }

    /**
     * @throws SPException
     */
    public function getAll(): array
    {
        throw new ServiceException(__u('Not implemented'));
    }

    /**
     * Increment a link's view counter
     *
     * @param PublicLinkModel $publicLink
     *
     * @throws ConstraintException
     * @throws QueryException
     * @throws ServiceException
     */
    public function addLinkView(PublicLinkModel $publicLink): bool
    {
        $useInfo = [];

        if (empty($publicLink->getHash())) {
            throw new ServiceException(__u('Public link hash not set'));
        }

        if (!empty($publicLink->getUseInfo())) {
            $publicLinkUseInfo = unserialize($publicLink->getUseInfo(), ['allowed_classes' => false]);

            if (is_array($publicLinkUseInfo)) {
                $useInfo = $publicLinkUseInfo;
            }
        }

        $useInfo[] = self::getUseInfo($publicLink->getHash(), $this->request);

        // False when the link is exhausted or expired: the repository makes both conditions of the
        // update, so this answers whether the view was actually recorded, and the caller must not
        // hand out the account unless it was.
        //
        // The usage list itself is still assembled from the row as it was read, so two views
        // landing together record one entry between them. The counter is exact — that is the one
        // that decides access — while the list is a log.
        return $this->publicLinkRepository->addLinkView(
            $publicLink->mutate(['useInfo' => Serde::serialize($useInfo)])
        );
    }

    /**
     * Update the usage information
     *
     * @return array{who: string, time: int, hash: string, agent: string, https: bool|null}
     */
    public static function getUseInfo(string $hash, RequestService $request): array
    {
        return [
            'who' => $request->getClientAddress(true),
            'time' => time(),
            'hash' => $hash,
            'agent' => $request->getHeader('User-Agent'),
            'https' => $request->isHttps(),
        ];
    }

    /**
     * @throws SPException
     */
    public function getByHash(string $hash): PublicLinkModel
    {
        $result = $this->publicLinkRepository->getByHash($hash);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('Link not found'));
        }

        return $result->getData(PublicLinkModel::class);
    }

    /**
     * Return the hash associated with an item
     *
     * @param int $id
     *
     * @return Simple
     * @throws SPException
     * @throws NoSuchItemException
     */
    public function getHashForItem(int $id): Simple
    {
        $result = $this->publicLinkRepository->getHashForItem($id);

        if ($result->getNumRows() === 0) {
            throw new NoSuchItemException(__u('Link not found'));
        }

        return $result->getData(Simple::class);
    }

    /**
     * Updates an item
     *
     * A link's vault holds the account it was sealed for, so pointing the link at another account
     * means sealing that account's data in its place. The edit form offers the account select, and
     * the update used to write the new `itemId` beside the old vault: the link was then listed, and
     * counted, as sharing the new account while serving the old one's password to whoever followed
     * it. When the account changes, the vault is re-sealed under the link's existing hash, so the
     * URL already handed out keeps working, and with the checks creating a link makes: the
     * profile's view-password permission, and `getDataForLink()`'s visibility filter.
     *
     * @throws SPException
     * @throws ConstraintException
     * @throws QueryException
     */
    public function update(PublicLinkModel $publicLink): void
    {
        // Step 1: read what is stored, to know whether the account is changing.
        $current = $this->publicLinkRepository->getById((int)$publicLink->getId());

        if ($current->getNumRows() === 0) {
            throw new NoSuchItemException(__u('Link not found'));
        }

        $stored = PublicLinkModel::buildFromSimpleModel($current->getData());

        // Step 2: a different account needs its own data sealed in the vault.
        if ($stored->getItemId() !== $publicLink->getItemId()) {
            $this->requirePasswordPermission();

            $publicLink = $publicLink->mutate(
                [
                    'data' => $this->getSecuredLinkData(
                        $publicLink->getItemId(),
                        $this->getPublicLinkKey($publicLink->getHash())
                    ),
                ]
            );
        }

        // Step 3: write it.
        // An update whose WHERE matched nothing has not updated anything, and answering the caller
        // with success for it reports an edit of something since deleted as saved. The repository
        // already counts the rows, and the connection sets FOUND_ROWS, so a save that changes no
        // field still matches its row and is not mistaken for a missing one. This is the check
        // eight of the other services already make.
        if (!$this->publicLinkRepository->update($publicLink)) {
            throw new NoSuchItemException(__u('Link not found'));
        }
    }

    /**
     * Refuses when the administrator has turned public links off
     *
     * The web hides its buttons then, which says nothing to the API nor to a request made by hand.
     *
     * @throws ServiceException
     */
    private function requireEnabled(): void
    {
        if (!$this->config->getConfigData()->isPublinksEnabled()) {
            throw ServiceException::error(__u('Public links disabled'), null, Code::BAD_REQUEST->value);
        }
    }
}
