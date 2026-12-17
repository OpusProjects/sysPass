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

namespace SP\Infrastructure\Adapter\In\Web\Controllers\Status;

use JsonException;
use SP\Domain\Common\Attributes\Action;
use SP\Domain\Common\Dtos\ActionResponse;
use SP\Domain\Common\Enums\ResponseType;

use SP\Domain\Common\Providers\Version;
use SP\Domain\Core\AppInfoInterface;
use SP\Domain\Core\Exceptions\CheckException;
use Throwable;

use function SP\__u;
use function SP\logger;
use function SP\processException;

/**
 * Class CheckReleaseController
 *
 * @package SP\Infrastructure\Adapter\In\Web\Controllers
 */
final class CheckReleaseController extends StatusBase
{

    private const TAG_VERSION_REGEX = '/v?(?P<major>\d+)\.(?P<minor>\d+)\.(?P<patch>\d+)(?:\.(?P<build>\d+))?(?P<pre_release>\-[a-z0-9\.]+)?$/';

    /**
     * checkReleaseAction
     *
     * @return ActionResponse
     * @throws JsonException
     */
    #[Action(ResponseType::JSON)]
    public function checkReleaseAction(): ActionResponse
    {
        // Deliberately the same answer the endpoint gives when the service says nothing useful:
        // a caller who may not ask learns only that there is no version to show.
        if (!$this->mayCheckStatus() || !$this->configData->isCheckUpdates()) {
            return ActionResponse::error(__u('Version unavailable'));
        }

        try {
            $this->extensionChecker->checkCurl(true);

            $request = $this->client->request('GET', AppInfoInterface::APP_UPDATES_URL);

            if ($request->getStatusCode() === 200
                && str_contains($request->getHeaderLine('content-type'), 'application/json')
            ) {
                $requestData = json_decode($request->getBody(), false, 512, JSON_THROW_ON_ERROR);

                if ($requestData !== null && !isset($requestData->message)
                    && preg_match(self::TAG_VERSION_REGEX, $requestData->tag_name, $matches)) {
                    $pubVersion = $matches['major'].
                                  $matches['minor'].
                                  $matches['patch'].
                                  '.'.
                                  ($matches['build'] ?? '' ?: '0');

                    if (Version::checkVersion(Version::getVersionStringNormalized(), $pubVersion)) {
                        return ActionResponse::ok('', [
                            'version'     => $requestData->tag_name,
                            'url'         => $requestData->html_url,
                            'title'       => $requestData->name,
                            'description' => $requestData->body,
                            'date'        => $requestData->published_at,
                        ]);
                    }

                    return ActionResponse::ok('');
                }

                if (isset($requestData->message)) {
                    logger($requestData->message);
                }
            }

            return ActionResponse::error(__u('Version unavailable'));
        } catch (CheckException $e) {
            return ActionResponse::error($e->getMessage());
        } catch (Throwable $e) {
            processException($e);

            return ActionResponse::error($e->getMessage());
        }
    }
}
