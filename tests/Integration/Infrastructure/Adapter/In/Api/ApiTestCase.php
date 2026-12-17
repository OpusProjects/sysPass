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

namespace SP\Tests\Integration\Infrastructure\Adapter\In\Api;

use DI\ContainerBuilder;
use Exception;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use SP\Application\Auth\Ports\AuthTokenService;
use SP\Application\Config\Ports\ConfigFileService;
use SP\Application\User\Ports\UserProfileService;
use SP\Application\User\Ports\UserService;
use SP\Domain\Core\Bootstrap\Path;
use SP\Infrastructure\Definitions\CoreDefinitions;
use SP\Infrastructure\Definitions\DomainDefinitions;
use SP\Domain\Auth\Models\AuthToken as AuthTokenModel;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Core\Acl\AclActionsInterface;
use SP\Domain\Core\Bootstrap\BootstrapInterface;
use SP\Domain\Core\Bootstrap\ModuleInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Infrastructure\Http\Ports\ResponseService;
use SP\Domain\User\Dtos\UserDto;
use SP\Domain\User\Models\ProfileData;
use SP\Infrastructure\Adapter\In\Api\Bootstrap;
use SP\Domain\Database\DatabaseConnectionData;
use SP\Domain\File\FileSystem;
use SP\Tests\Support\DatabaseTrait;
use stdClass;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

use function SP\Tests\getDbHandler;
use function SP\Tests\getResource;

/**
 * Base class for the REST API controller tests.
 *
 * Builds the REAL container (like CliTestCase) against a REAL database seeded
 * with the fixtures, and drives the real REST Bootstrap dispatch — exactly what
 * public/api.php does. Each call authenticates with a real, crypto-backed auth
 * token created through AuthTokenService.
 *
 * The REST envelope the product emits: success => HTTP 200/201 with
 * {data, message?, count?, itemId?}; error => 4xx with {error:{message, detail?}}.
 */
abstract class ApiTestCase extends TestCase
{
    use DatabaseTrait;

    /** The token password. */
    protected const AUTH_TOKEN_PASS = '123456';
    /** The master password stored in the fixture DB. */
    private const MASTER_PASS = '12345678900';
    private const ADMIN_USER_ID = 1;

    /** actionId => [HTTP method, REST path template]. */
    private const REST_ROUTES = [
        AclActionsInterface::ACCOUNT_SEARCH    => ['GET', '/api/v1/accounts'],
        AclActionsInterface::ACCOUNT_CREATE    => ['POST', '/api/v1/accounts'],
        AclActionsInterface::ACCOUNT_VIEW      => ['GET', '/api/v1/accounts/{id}'],
        AclActionsInterface::ACCOUNT_EDIT      => ['PUT', '/api/v1/accounts/{id}'],
        AclActionsInterface::ACCOUNT_DELETE    => ['DELETE', '/api/v1/accounts/{id}'],
        AclActionsInterface::ACCOUNT_VIEW_PASS   => ['POST', '/api/v1/accounts/{id}/password'],
        AclActionsInterface::ACCOUNT_EDIT_PASS   => ['PUT', '/api/v1/accounts/{id}/password'],
        AclActionsInterface::ACCOUNT_FILE_UPLOAD => ['POST', '/api/v1/accounts/{id}/files'],
        AclActionsInterface::CATEGORY_SEARCH   => ['GET', '/api/v1/categories'],
        AclActionsInterface::CATEGORY_CREATE   => ['POST', '/api/v1/categories'],
        AclActionsInterface::CATEGORY_VIEW     => ['GET', '/api/v1/categories/{id}'],
        AclActionsInterface::CATEGORY_EDIT     => ['PUT', '/api/v1/categories/{id}'],
        AclActionsInterface::CATEGORY_DELETE   => ['DELETE', '/api/v1/categories/{id}'],
        AclActionsInterface::CLIENT_SEARCH     => ['GET', '/api/v1/clients'],
        AclActionsInterface::CLIENT_CREATE     => ['POST', '/api/v1/clients'],
        AclActionsInterface::CLIENT_VIEW       => ['GET', '/api/v1/clients/{id}'],
        AclActionsInterface::CLIENT_EDIT       => ['PUT', '/api/v1/clients/{id}'],
        AclActionsInterface::CLIENT_DELETE     => ['DELETE', '/api/v1/clients/{id}'],
        AclActionsInterface::TAG_SEARCH        => ['GET', '/api/v1/tags'],
        AclActionsInterface::TAG_CREATE        => ['POST', '/api/v1/tags'],
        AclActionsInterface::TAG_VIEW          => ['GET', '/api/v1/tags/{id}'],
        AclActionsInterface::TAG_EDIT          => ['PUT', '/api/v1/tags/{id}'],
        AclActionsInterface::TAG_DELETE        => ['DELETE', '/api/v1/tags/{id}'],
        AclActionsInterface::GROUP_SEARCH      => ['GET', '/api/v1/user-groups'],
        AclActionsInterface::GROUP_CREATE      => ['POST', '/api/v1/user-groups'],
        AclActionsInterface::GROUP_VIEW        => ['GET', '/api/v1/user-groups/{id}'],
        AclActionsInterface::GROUP_EDIT        => ['PUT', '/api/v1/user-groups/{id}'],
        AclActionsInterface::GROUP_DELETE      => ['DELETE', '/api/v1/user-groups/{id}'],
        AclActionsInterface::CUSTOMFIELD_SEARCH => ['GET', '/api/v1/custom-fields'],
        AclActionsInterface::CUSTOMFIELD_CREATE => ['POST', '/api/v1/custom-fields'],
        AclActionsInterface::CUSTOMFIELD_VIEW   => ['GET', '/api/v1/custom-fields/{id}'],
        AclActionsInterface::CUSTOMFIELD_EDIT   => ['PUT', '/api/v1/custom-fields/{id}'],
        AclActionsInterface::CUSTOMFIELD_DELETE => ['DELETE', '/api/v1/custom-fields/{id}'],
        AclActionsInterface::PUBLICLINK_SEARCH  => ['GET', '/api/v1/public-links'],
        AclActionsInterface::PUBLICLINK_CREATE  => ['POST', '/api/v1/public-links'],
        AclActionsInterface::PUBLICLINK_VIEW    => ['GET', '/api/v1/public-links/{id}'],
        AclActionsInterface::PUBLICLINK_DELETE  => ['DELETE', '/api/v1/public-links/{id}'],
        AclActionsInterface::PUBLICLINK_REFRESH => ['POST', '/api/v1/public-links/{id}/refresh'],
        AclActionsInterface::NOTIFICATION_SEARCH => ['GET', '/api/v1/notifications'],
        AclActionsInterface::NOTIFICATION_CREATE => ['POST', '/api/v1/notifications'],
        AclActionsInterface::NOTIFICATION_VIEW   => ['GET', '/api/v1/notifications/{id}'],
        AclActionsInterface::NOTIFICATION_EDIT   => ['PUT', '/api/v1/notifications/{id}'],
        AclActionsInterface::NOTIFICATION_DELETE => ['DELETE', '/api/v1/notifications/{id}'],
        AclActionsInterface::NOTIFICATION_CHECK  => ['PUT', '/api/v1/notifications/{id}/check'],
        AclActionsInterface::USER_SEARCH       => ['GET', '/api/v1/users'],
        AclActionsInterface::USER_CREATE       => ['POST', '/api/v1/users'],
        AclActionsInterface::USER_VIEW         => ['GET', '/api/v1/users/{id}'],
        AclActionsInterface::USER_EDIT         => ['PUT', '/api/v1/users/{id}'],
        AclActionsInterface::USER_DELETE       => ['DELETE', '/api/v1/users/{id}'],
        AclActionsInterface::CONFIG_BACKUP_RUN => ['POST', '/api/v1/config/backup'],
        AclActionsInterface::CONFIG_EXPORT_RUN => ['POST', '/api/v1/config/export'],
        AclActionsInterface::PROFILE_SEARCH    => ['GET', '/api/v1/profiles'],
        AclActionsInterface::PROFILE_CREATE    => ['POST', '/api/v1/profiles'],
        AclActionsInterface::PROFILE_VIEW      => ['GET', '/api/v1/profiles/{id}'],
        AclActionsInterface::PROFILE_EDIT      => ['PUT', '/api/v1/profiles/{id}'],
        AclActionsInterface::PROFILE_DELETE    => ['DELETE', '/api/v1/profiles/{id}'],
        AclActionsInterface::AUTHTOKEN_SEARCH  => ['GET', '/api/v1/auth-tokens'],
        AclActionsInterface::AUTHTOKEN_CREATE  => ['POST', '/api/v1/auth-tokens'],
        AclActionsInterface::AUTHTOKEN_VIEW    => ['GET', '/api/v1/auth-tokens/{id}'],
        AclActionsInterface::AUTHTOKEN_EDIT    => ['PUT', '/api/v1/auth-tokens/{id}'],
        AclActionsInterface::AUTHTOKEN_DELETE  => ['DELETE', '/api/v1/auth-tokens/{id}'],
        AclActionsInterface::EVENTLOG_SEARCH   => ['GET', '/api/v1/event-log'],
        AclActionsInterface::EVENTLOG_CLEAR    => ['DELETE', '/api/v1/event-log'],
    ];

    private static ?array $apiModuleDefinitions = null;
    protected string      $configPath;

    protected function setUp(): void
    {
        parent::setUp();

        self::loadFixtures();
        self::truncateTable('AuthToken');

        // The fixture's User.preferences / UserProfile.profile are sysPass 3.2's own serialization,
        // under the SP\DataModel class names, which the hydrators cannot read. An installation is
        // brought out of that format by the upgrade (UpgradeLegacySerializedData) or by
        // sp:convertLegacyData — see ConvertLegacyDataCommandTest, which converts these very rows.
        // These API tests authenticate as the admin user (id 1, ACL bypassed) and never assert this
        // data, so it is simply replaced: NULL preferences, and an empty current ProfileData.
        $conn = getDbHandler()->getConnection();
        $conn->exec('UPDATE `User` SET `preferences` = NULL');
        $profile = $conn->prepare('UPDATE `UserProfile` SET `profile` = ?');
        $profile->execute([serialize(new ProfileData())]);

        // Real (non-vfs) dirs: config for an installed config.xml, and
        // cache/tmp/backup because PharData (backup/export) cannot use vfsStream
        $this->cleanApiTestRoot();

        $this->configPath = FileSystem::buildPath(self::apiTestRoot(), 'config');

        foreach ([$this->configPath, self::cachePath(), self::tmpPath(), self::backupPath()] as $dir) {
            if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new Exception(sprintf('Directory "%s" was not created', $dir));
            }
        }

        // The fixture config.xml is not "installed" and has no DB name; patch it so
        // Init's checkInstalled / checkDatabaseTables pass (the actual DB connection
        // is the real getDbHandler() override, so the creds here are not used). It
        // also predates the appVersion/databaseVersion fields (both empty), which
        // Init's checkUpgradeNeeded() reads as an outdated install; set them to the
        // current version so these tests represent an up-to-date instance.
        $dbConn = DatabaseConnectionData::getFromEnvironment();
        $currentVersion = Version::getVersionStringNormalized();
        $config = getResource('config', 'config.xml');
        $config = preg_replace('#<installed>.*?</installed>#', '<installed>1</installed>', $config);
        $config = preg_replace('#<dbName>.*?</dbName>#', '<dbName>' . $dbConn->getDbName() . '</dbName>', $config);
        $config = preg_replace('#<dbHost>.*?</dbHost>#', '<dbHost>' . $dbConn->getDbHost() . '</dbHost>', $config);
        $config = preg_replace('#<appVersion>.*?</appVersion>#', "<appVersion>{$currentVersion}</appVersion>", $config);
        $config = preg_replace(
            '#<databaseVersion>.*?</databaseVersion>#',
            "<databaseVersion>{$currentVersion}</databaseVersion>",
            $config
        );

        if ($this->isDemoEnabled()) {
            $config = preg_replace('#<demoEnabled>.*?</demoEnabled>#', '<demoEnabled>1</demoEnabled>', $config);
        }

        file_put_contents(FileSystem::buildPath($this->configPath, 'config.xml'), $config);
    }

    /**
     * Demo mode is off everywhere except the tests that assert what it refuses. The config the
     * API reads is a real file written in setUp(), so this has to be decided before the request
     * rather than stubbed on a container.
     */
    protected function isDemoEnabled(): bool
    {
        return false;
    }

    protected function tearDown(): void
    {
        $this->cleanApiTestRoot();

        parent::tearDown();
    }

    private function cleanApiTestRoot(): void
    {
        if (is_dir(self::apiTestRoot())) {
            FileSystem::rmdirRecursive(self::apiTestRoot());
        }
    }

    /**
     * Call an API action and return the decoded REST response.
     *
     * @return stdClass {status:int, body:stdClass}
     * @throws Exception
     */
    final protected function callApi(int $actionId, array $params, ?int $asUserId = null): stdClass
    {
        // Create the auth token first (in its own container) — it persists in the
        // shared real DB for the dispatch container's lookup
        $token = $this->createToken($actionId, $asUserId);

        $request = $this->buildRestRequest($actionId, $token, $params);

        $dic = $this->buildContainer($request);

        Bootstrap::run($dic->get(BootstrapInterface::class), $dic->get(ModuleInterface::class));

        $response = $dic->get(ResponseService::class)->getResponse();

        return (object)[
            'status' => $response->getStatusCode(),
            'body' => json_decode($response->getContent(), false, 512, JSON_THROW_ON_ERROR),
            'headers' => $response->headers,
        ];
    }

    /**
     * Drive the REST dispatch with a request built by hand, for the cases callApi() cannot
     * express: a path that matches no route, a method the path does not accept, or a call with a
     * token that is missing or wrong.
     *
     * @param array<string, mixed> $params
     * @return stdClass {status:int, body:stdClass|null}
     * @throws Exception
     */
    final protected function callApiPath(
        string  $method,
        string  $path,
        array   $params = [],
        ?string $authorization = null,
        ?string $rawBody = null
    ): stdClass {
        $request = $method === 'GET'
            ? SymfonyRequest::create($path, $method, $params)
            : SymfonyRequest::create(
                $path,
                $method,
                [],
                [],
                [],
                [],
                $rawBody ?? json_encode($params, JSON_THROW_ON_ERROR)
            );

        $request->headers->set('Content-Type', 'application/json');

        if ($authorization !== null) {
            $request->headers->set('Authorization', $authorization);
        }

        $dic = $this->buildContainer($request);

        Bootstrap::run($dic->get(BootstrapInterface::class), $dic->get(ModuleInterface::class));

        $response = $dic->get(ResponseService::class)->getResponse();

        return (object)[
            'status' => $response->getStatusCode(),
            'body' => json_decode($response->getContent(), false),
        ];
    }

    /**
     * Grants profile permissions, through the application's own profile service.
     *
     * The API asks the token user's profile on every call, as the web does, and the fixture's
     * profiles grant nothing: a test acting as a non-administrator has to give that user the
     * permission for the action first, or it is refused before reaching what it is about. The
     * fixtures are reloaded for every test, so a grant does not outlive the test that made it.
     *
     * @param array<string, bool> $flags
     * @throws Exception
     */
    final protected function grantProfile(int $profileId, array $flags): void
    {
        $profileService = $this->buildContainer()->get(UserProfileService::class);
        $profile = $profileService->getById($profileId);
        $data = $profile->hydrate(ProfileData::class) ?? new ProfileData();

        $profileService->update($profile->dehydrate($data->mutate($flags)));
    }

    /**
     * A real token for the given action, for a test that then sends it by hand.
     *
     * @throws Exception
     */
    final protected function issueToken(int $actionId, ?int $asUserId = null): string
    {
        return $this->createToken($actionId, $asUserId);
    }

    /**
     * @throws Exception
     */
    private function createToken(int $actionId, ?int $asUserId = null): string
    {
        // One token per call; a repeated action would otherwise duplicate-key
        self::truncateTable('AuthToken');

        $dic = $this->buildContainer();

        $context = $dic->get(Context::class);
        $context->initialize();
        $context->setUserData(
            UserDto::fromModel($dic->get(UserService::class)->getById(self::ADMIN_USER_ID))
        );
        // Needed to build the secure-token vault (getMasterKeyFromContext)
        $context->setTrasientKey(Context::MASTER_PASSWORD_KEY, self::MASTER_PASS);

        $authTokenService = $dic->get(AuthTokenService::class);

        // $asUserId issues the token for another user, so a test can act as somebody who does
        // not own the account. It defaults to the admin, whose ACL bypass every other test relies on.
        $id = $authTokenService->create(
            new AuthTokenModel([
                'actionId' => $actionId,
                'userId' => $asUserId ?? self::ADMIN_USER_ID,
                'hash' => self::AUTH_TOKEN_PASS,
                'createdBy' => self::ADMIN_USER_ID,
            ])
        );

        return $authTokenService->getById($id)->getToken();
    }

    private function buildRestRequest(int $actionId, string $token, array $params): SymfonyRequest
    {
        [$method, $pathTemplate] = self::REST_ROUTES[$actionId];

        $id = $params['id'] ?? null;
        unset($params['id']);

        $path = str_replace('{id}', (string)($id ?? 0), $pathTemplate);

        // RestApiRequest reads params from the query string and the JSON body (and
        // route attributes for {id}); the auth token comes from the Authorization
        // header. For GET everything goes in the query; for write methods it must
        // go in the JSON body (Symfony's Request::create routes the 3rd arg into
        // the request bag for non-GET, which RestApiRequest does not read).
        $params['tokenPass'] = self::AUTH_TOKEN_PASS;

        if ($method === 'GET') {
            $request = SymfonyRequest::create($path, $method, $params);
        } else {
            $request = SymfonyRequest::create(
                $path,
                $method,
                [],
                [],
                [],
                [],
                json_encode($params, JSON_THROW_ON_ERROR)
            );
        }

        $request->headers->set('Authorization', 'Bearer ' . $token);
        $request->headers->set('Content-Type', 'application/json');

        return $request;
    }

    /**
     * @throws Exception
     */
    private function buildContainer(?SymfonyRequest $request = null): ContainerInterface
    {
        $_ENV['CONFIG_PATH'] = $this->configPath;

        try {
            $coreDefinitions = CoreDefinitions::getDefinitions(REAL_APP_ROOT, 'api');
        } finally {
            unset($_ENV['CONFIG_PATH']);
        }

        // Real runtime dirs (avoid the repo's var/ and vfsStream)
        $coreDefinitions['paths'] = array_map(
            static fn(array $path) => match ($path[0]) {
                Path::CACHE => [Path::CACHE, self::cachePath()],
                Path::TMP => [Path::TMP, self::tmpPath()],
                Path::BACKUP => [Path::BACKUP, self::backupPath()],
                default => $path,
            },
            $coreDefinitions['paths']
        );

        if (self::$apiModuleDefinitions === null) {
            self::$apiModuleDefinitions = FileSystem::require(
                FileSystem::buildPath(REAL_APP_ROOT, 'src', 'Infrastructure', 'Adapter', 'In', 'Api', 'module.php')
            );
        }

        $overrides = [DbStorageHandler::class => getDbHandler()];

        if ($request !== null) {
            $overrides[SymfonyRequest::class] = $request;
        }

        $builder = new ContainerBuilder();
        $builder->addDefinitions(
            DomainDefinitions::getDefinitions(),
            $coreDefinitions,
            self::$apiModuleDefinitions,
            $overrides
        );

        return $builder->build();
    }

    private static function apiTestRoot(): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'syspass-api-tests';
    }

    protected static function cachePath(): string
    {
        return FileSystem::buildPath(self::apiTestRoot(), 'cache');
    }

    protected static function tmpPath(): string
    {
        return FileSystem::buildPath(self::apiTestRoot(), 'tmp');
    }

    protected static function backupPath(): string
    {
        return FileSystem::buildPath(self::apiTestRoot(), 'backup');
    }
}
