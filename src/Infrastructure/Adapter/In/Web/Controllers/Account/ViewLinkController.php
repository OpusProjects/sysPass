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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\Account;

use SP\Domain\Core\UI\ThemeIconsInterface;
use Defuse\Crypto\Exception\EnvironmentIsBrokenException;
use SP\Application\Application;
use SP\Domain\Core\Events\Event;
use SP\Domain\Core\Events\EventMessage;
use SP\Domain\Account\Dtos\AccountViewDto;
use SP\Application\Account\Ports\AccountService;
use SP\Application\Account\Ports\PublicLinkService;
use SP\Domain\Common\Adapters\Serde;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;
use SP\Domain\Common\Models\Simple;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Infrastructure\Crypt\Crypt;
use SP\Domain\Crypt\Vault;
use SP\Domain\Core\Exceptions\ConstraintException;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Domain\Core\Exceptions\QueryException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Http\Providers\Uri;
use SP\Domain\Image\Ports\ImageService;
use SP\Domain\Core\Exceptions\NoSuchItemException;
use SP\Infrastructure\Adapter\In\Web\Util\ErrorUtil;
use SP\Infrastructure\Adapter\In\Web\Controllers\Helpers\WebControllerHelper;

use function SP\__;
use function SP\__u;
use function SP\logger;

/**
 * Class ViewLinkController
 */
final class ViewLinkController extends AccountControllerBase
{
    private readonly ThemeIconsInterface $icons;

    public function __construct(
        Application                        $application,
        WebControllerHelper                $webControllerHelper,
        private readonly AccountService    $accountService,
        private readonly PublicLinkService $publicLinkService,
        private readonly ImageService      $imageUtil
    ) {
        parent::__construct($application, $webControllerHelper);

        $this->icons = $this->theme->getIcons();
    }

    /**
     * View public link action
     *
     * @param string $hash Link's hash
     * @return ActionResponse
     * @throws EnvironmentIsBrokenException
     * @throws ConstraintException
     * @throws CryptException
     * @throws QueryException
     * @throws SPException
     */
    #[Action(ResponseType::PLAIN_TEXT)]
    public function viewLinkAction(string $hash): ActionResponse
    {
        $this->layoutHelper->getPublicLayout('account-link', 'account');

        // A hash nobody ever issued is answered exactly like one that has expired or been used
        // up. Letting the not-found exception out instead produced a different response for the
        // two — a bare error string rather than this page — which told whoever was holding the
        // hash whether it had ever been real.
        $publicLink = null;

        try {
            $publicLink = $this->publicLinkService->getByHash($hash);
        } catch (NoSuchItemException) {
            logger(sprintf('Public link not found: %s', $hash));
        }

        // Spending the view is what decides whether to serve. The expiry and the view limit used
        // to be tested here, against a row that had already been read, and the counter was then
        // incremented — so two requests arriving together on a link with one view left both got
        // past the test and both were served. A link issued to be followed once handed the
        // account out twice. Both conditions now live in that update, and it reports whether it
        // applied.
        //
        // Turned off, public links are over for the ones already handed out too.
        if ($publicLink !== null
            && $this->configData->isPublinksEnabled()
            && $this->publicLinkService->addLinkView($publicLink)
        ) {
            $this->accountService->incrementViewCounter($publicLink->getItemId());
            $this->accountService->incrementDecryptCounter($publicLink->getItemId());

            $accountViewDto = AccountViewDto::fromModel(
                self::unsealAccount(
                    Vault::fromSerialized($publicLink->getData() ?? '', new Crypt())->getData(
                        $this->publicLinkService->getPublicLinkKey($publicLink->getHash())->getKey()
                    )
                )
            );

            $this->view->assign(
                'title',
                [
                    'class' => 'titleNormal',
                    'name' => __('Account Details'),
                    'icon' => $this->icons->view()->getIcon(),
                ]
            );

            $this->view->assign('isView', true);
            $useImage = $this->configData->isPublinksImageEnabled()
                        || $this->configData->isAccountPassToImage();
            $this->view->assign('useImage', $useImage);

            if ($useImage) {
                $this->view->assign(
                    'accountPassImage',
                    $this->imageUtil->convertText($accountViewDto->pass)
                );
            }

            $this->view->assign('accountData', $accountViewDto);

            $clientAddress = $this->configData->isDemoEnabled()
                ? '***'
                : $this->request->getClientAddress(true);

            $baseUrl = ($this->configData->getApplicationUrl() ?: $this->uriContext->getWebUri()) .
                       $this->uriContext->getSubUri();

            $deepLink = new Uri($baseUrl);
            $deepLink->addParam(
                'r',
                sprintf(
                    "%s/%s",
                    $this->acl->getRouteFor(AclActionsInterface::ACCOUNT_VIEW),
                    $accountViewDto->getId()
                )
            );

            $this->eventDispatcher->notify(new Event(
                'show.account.link',
                $this,
                EventMessage::build(__u('Link viewed'))
                                ->addDetail(__u('Account'), $accountViewDto->getName())
                                ->addDetail(__u('Client'), $accountViewDto->getClientName())
                                ->addDetail(__u('Agent'), $this->request->getHeader('User-Agent'))
                                ->addDetail(__u('HTTPS'), $this->request->isHttps() ? __u('ON') : __u('OFF'))
                                ->addDetail(__u('IP'), $clientAddress)
                                ->addDetail(
                                    __u('Link'),
                                    $deepLink->getUriSigned($this->configData->getPasswordSalt() ?? '')
                                )
                                ->addExtra('userId', $publicLink->getUserId())
                                ->addExtra('notify', $publicLink->isNotify())
            ));
        } else {
            // Not rendered here: the action returns the rendered view below, and echoing it
            // as well sends the page twice.
            ErrorUtil::showErrorInView(
                $this->view,
                ErrorUtil::ERR_PAGE_NO_PERMISSION,
                false,
                'account-link'
            );
        }

        return ActionResponse::ok($this->render());
    }

    /**
     * The account inside a link
     *
     * The links made by sysPass 3 hold one of its own classes, with the properties named the same.
     *
     * @throws SPException
     */
    private static function unsealAccount(string $serialized): Simple
    {
        try {
            return Serde::deserialize($serialized, Simple::class);
        } catch (SPException) {
            return new Simple(Serde::deserializeProperties($serialized));
        }
    }
}
