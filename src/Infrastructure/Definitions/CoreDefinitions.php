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

namespace SP\Infrastructure\Definitions;

use SP\Infrastructure\Database\MysqlQueryFactory;
use SP\Infrastructure\Adapter\Out\Upgrade\Repositories\LegacySerializedData as LegacySerializedDataRepositoryAdapter;
use SP\Domain\Upgrade\Ports\LegacySerializedDataRepository;
use SP\Domain\Upgrade\Services\UpgradeLegacySerializedData;
use Aura\SqlQuery\QueryFactory;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogHandler as MSyslogHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Logger;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use SessionHandlerInterface;
use SP\Infrastructure\Acl\Acl;
use SP\Infrastructure\Acl\Actions;
use SP\Infrastructure\AppLock;
use SP\Domain\Core\Bootstrap\Path;
use SP\Domain\Core\Bootstrap\PathsContext;
use SP\Infrastructure\Bootstrap\RouteContext;
use SP\Infrastructure\Bootstrap\UriContext;
use SP\Infrastructure\Context\Stateless;
use SP\Infrastructure\Crypt\Crypt;
use SP\Infrastructure\Crypt\CryptPKI;
use SP\Infrastructure\Crypt\CryptSessionHandler;
use SP\Infrastructure\Crypt\RequestBasedPassword;
use SP\Infrastructure\Crypt\Session as CryptSession;
use SP\Infrastructure\Crypt\UuidCookie;
use SP\Infrastructure\Events\EventDispatcher;
use SP\Infrastructure\Language;
use SP\Infrastructure\MimeTypes;
use SP\Infrastructure\PhpExtensionChecker;
use SP\Infrastructure\ProvidersHelper;
use SP\Infrastructure\UI\Theme;
use SP\Infrastructure\UI\ThemeContext;
use SP\Infrastructure\UI\ThemeIcons;
use SP\Domain\Auth\Ports\LdapActionsService;
use SP\Domain\Auth\Ports\LdapAuthService;
use SP\Domain\Auth\Ports\LdapConnectionHandler;
use SP\Domain\Auth\Ports\LdapService;
use SP\Domain\Auth\Providers\AuthProvider;
use SP\Domain\Auth\Providers\AuthProviderService;
use SP\Domain\Auth\Providers\AuthType;
use SP\Domain\Auth\Providers\Browser\BrowserAuth;
use SP\Domain\Auth\Providers\Browser\BrowserAuthService;
use SP\Domain\Auth\Providers\Database\DatabaseAuth;
use SP\Domain\Auth\Providers\Database\DatabaseAuthService;
use SP\Domain\Auth\Providers\Ldap\LdapActions;
use SP\Domain\Auth\Providers\Ldap\LdapAuth;
use SP\Domain\Auth\Providers\Ldap\LdapBase;
use SP\Domain\Auth\Providers\Ldap\LdapConnection;
use SP\Domain\Auth\Providers\Ldap\LdapParams;
use SP\Domain\Common\Providers\Filter;
use SP\Domain\Config\Ports\ConfigDataInterface;
use SP\Application\Application;
use SP\Application\Config\Ports\ConfigFileService;
use SP\Application\Config\Services\ConfigFile;
use SP\Domain\Core\Acl\AclInterface;
use SP\Domain\Core\Acl\ActionsInterface;
use SP\Domain\Core\Bootstrap\RouteContextData;
use SP\Domain\Core\Bootstrap\UriContextInterface;
use SP\Domain\Core\Context\Context;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Crypt\Ports\SessionKeyService;
use SP\Domain\Core\Crypt\CryptPKIHandler;
use SP\Domain\Core\Crypt\RequestBasedPasswordInterface;
use SP\Domain\Core\Crypt\UuidCookieInterface;
use SP\Domain\Core\Events\EventDispatcherInterface;
use SP\Domain\Core\File\MimeTypesService;
use SP\Domain\Core\LanguageInterface;
use SP\Domain\Core\PhpExtensionCheckerService;
use SP\Domain\Core\Ports\AppLockHandler;
use SP\Domain\Core\UI\ThemeContextInterface;
use SP\Domain\Core\UI\ThemeIconsInterface;
use SP\Domain\Core\UI\ThemeInterface;
use SP\Application\Crypt\Ports\SecureSessionService;
use SP\Application\Crypt\Services\SecureSession;
use SP\Domain\Database\Ports\DatabaseFileFactory;
use SP\Domain\Database\Ports\DatabaseFileInterface;
use SP\Domain\Database\Ports\DatabaseInterface;
use SP\Domain\Database\Ports\DatabaseUtilService;
use SP\Domain\Database\Ports\QueryDataFactory;
use SP\Domain\Database\Ports\DbStorageHandler;
use SP\Domain\Export\Dtos\BackupFile as BackupFileDto;
use SP\Domain\Export\Dtos\BackupFiles;
use SP\Domain\Export\Dtos\BackupType;
use SP\Application\Export\Ports\BackupFileService;
use SP\Application\Export\Services\BackupFile;
use SP\Infrastructure\Http\Client;
use SP\Domain\Http\Ports\RequestService;
use SP\Infrastructure\Http\Ports\ResponseService;
use SP\Infrastructure\Http\Services\Request;
use SP\Infrastructure\Http\Services\Response;
use SP\Infrastructure\Bootstrap\Router;
use SP\Domain\Install\Adapters\InstallData;
use SP\Domain\Install\Adapters\InstallDataFactory;
use SP\Domain\Install\Services\DatabaseSetupService;
use SP\Application\Install\Services\MysqlSetup;
use SP\Domain\Log\Ports\FileHandlerProvider;
use SP\Infrastructure\Log\Providers\DatabaseHandler;
use SP\Infrastructure\Log\Providers\LogHandler;
use SP\Domain\Notification\Ports\MailerInterface;
use SP\Application\Notification\Services\Mail;
use SP\Application\Notification\Services\MailEvent;
use SP\Application\Notification\Services\NotificationEvent;
use SP\Domain\Notification\Services\PhpMailerService;
use SP\Domain\Storage\Ports\FileCacheService;
use SP\Domain\Upgrade\Ports\UpgradeService;
use SP\Domain\Upgrade\Services\Upgrade;
use SP\Domain\Upgrade\Services\UpgradeConfigText;
use SP\Domain\Upgrade\Services\UpgradeDatabase;
use SP\Infrastructure\Database\Database;
use SP\Infrastructure\Database\DatabaseUtil;
use SP\Domain\Database\DatabaseConnectionData;
use SP\Infrastructure\Database\MysqlFileParser;
use SP\Infrastructure\Database\QueryDataFactory as InfraQueryDataFactory;
use SP\Infrastructure\Database\MysqlFileParserFactory;
use SP\Infrastructure\Database\MysqlHandler;
use SP\Infrastructure\File\FileCache;
use SP\Infrastructure\File\FileHandler;
use SP\Domain\File\FileSystem;
use SP\Infrastructure\File\XmlFileStorage;
use SP\Infrastructure\File\YamlFileStorage;
use SP\Infrastructure\Adapter\In\Web\View\OutputHandler;
use SP\Infrastructure\Adapter\In\Web\View\OutputHandlerInterface;
use SP\Infrastructure\Adapter\In\Web\View\Template;
use SP\Infrastructure\Adapter\In\Web\View\TemplateInterface;
use SP\Infrastructure\Adapter\In\Web\View\TemplateResolver;
use SP\Infrastructure\Adapter\In\Web\View\TemplateResolverInterface;

use function DI\autowire;
use function DI\create;
use function DI\factory;
use function DI\get;
use function SP\getFromEnv;

/**
 * Class CoreDefinitions
 */
final class CoreDefinitions
{
    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(string $rootPath, string $module): array
    {
        return [
            'paths' => self::getPaths($rootPath),
            PathsContext::class => factory(static function (ContainerInterface $container) {
                $pathsContext = new PathsContext();
                $pathsContext->addPaths($container->get('paths'));

                return $pathsContext;
            }),
            SymfonyRequest::class => factory([SymfonyRequest::class, 'createFromGlobals']),
            RequestService::class => autowire(Request::class),
            // Inject SymfonyResponse explicitly: Response's constructor defaults it to
            // `new SymfonyResponse()`, and PHP-DI cannot compile a literal object default.
            ResponseService::class => create(Response::class)
                ->constructor(create(SymfonyResponse::class)),
            Router::class => autowire(),
            UriContextInterface::class => autowire(UriContext::class),
            Context::class => create(Stateless::class),
            EventDispatcherInterface::class => create(EventDispatcher::class),
            ConfigFileService::class => create(ConfigFile::class)
                ->constructor(
                    create(XmlFileStorage::class)
                        ->constructor(
                            factory(static function (PathsContext $p) {
                                // FileHandler extends SplFileObject, which opens the file in its
                                // constructor and throws if it is missing. On a fresh install
                                // config.xml does not exist yet, so open it 'c+' (read/write,
                                // create-if-missing, no truncate) — matching FileCacheBase. A new
                                // file is empty, so XmlFileStorage::load() throws a FileException
                                // that ConfigFile::loadFromFile() catches, falling back to
                                // generateNewConfig(), which then writes the initial config through
                                // this same writable handle.
                                return new FileHandler($p[Path::CONFIG_FILE], 'c+');
                            })
                        ),
                    create(FileCache::class)
                        ->constructor(
                            factory(
                                static fn(PathsContext $p) => FileSystem::buildPath($p[Path::CACHE], 'config.cache')
                            )
                        ),
                    get(Context::class)
                ),
            ConfigDataInterface::class => factory([ConfigFileService::class, 'getConfigData']),
            InstallData::class => factory([InstallDataFactory::class, 'buildFromRequest']),
            DatabaseConnectionData::class => factory(
                static function (ConfigDataInterface $configData, InstallData $installData) {
                    if (!$configData->isInstalled()) {
                        return DatabaseConnectionData::getFromInstallData($installData);
                    }

                    if (DatabaseConnectionData::hasEnvironmentConfig()) {
                        return DatabaseConnectionData::getFromEnvironment();
                    }

                    return DatabaseConnectionData::getFromConfig($configData);
                }
            ),
            DatabaseFileInterface::class => create(MysqlFileParser::class)
                ->constructor(
                    create(FileHandler::class)
                        ->constructor(factory(static fn(PathsContext $pathsContext) => $pathsContext[Path::SQL_FILE]))
                ),
            DatabaseFileFactory::class => autowire(MysqlFileParserFactory::class),
            DatabaseUtilService::class => autowire(DatabaseUtil::class),
            QueryDataFactory::class => autowire(InfraQueryDataFactory::class),
            DbStorageHandler::class => autowire(MysqlHandler::class),
            DatabaseSetupService::class => autowire(MysqlSetup::class),
            ActionsInterface::class =>
                static fn(PathsContext $pathsContext) => new Actions(
                    new FileCache(FileSystem::buildPath($pathsContext[Path::CACHE], 'actions.cache')),
                    new YamlFileStorage(new FileHandler($pathsContext[Path::ACTIONS_FILE]))
                ),
            MimeTypesService::class =>
                static fn(PathsContext $pathsContext) => new MimeTypes(
                    new FileCache(FileSystem::buildPath($pathsContext[Path::CACHE], 'mime.cache')),
                    new YamlFileStorage(new FileHandler($pathsContext[Path::MIMETYPES_FILE]))
                ),
            AclInterface::class => autowire(Acl::class)
                ->constructorParameter('actions', get(ActionsInterface::class)),
            ThemeContextInterface::class => autowire(ThemeContext::class)
                ->constructorParameter(
                    'basePath',
                    factory(static fn(PathsContext $p) => $p[Path::VIEW])
                )
                ->constructorParameter('baseUri', factory([UriContextInterface::class, 'getWebRoot']))
                ->constructorParameter('module', $module)
                ->constructorParameter('name', factory([Theme::class, 'getThemeName'])),
            ThemeIconsInterface::class => factory([ThemeIcons::class, 'loadIcons'])
                ->parameter(
                    'cache',
                    create(FileCache::class)
                        ->constructor(
                            factory(
                                static fn(PathsContext $p) => FileSystem::buildPath(
                                    $p[Path::CACHE],
                                    ThemeIcons::ICONS_CACHE_FILE
                                )
                            )
                        )
                ),
            ThemeInterface::class => autowire(Theme::class),
            TemplateInterface::class => autowire(Template::class)
                ->constructorParameter('base', factory(static fn(RouteContextData $r) => $r->controller)),
            DatabaseAuthService::class => autowire(DatabaseAuth::class),
            BrowserAuthService::class => autowire(BrowserAuth::class),
            LdapParams::class => factory([LdapParams::class, 'fromConfig']),
            LdapService::class => factory([LdapBase::class, 'factory']),
            LdapConnectionHandler::class => autowire(LdapConnection::class),
            LdapActionsService::class => autowire(LdapActions::class),
            LdapAuthService::class => autowire(LdapAuth::class),
            AuthProviderService::class => factory(
                static function (
                    AuthProvider        $authProvider,
                    ConfigDataInterface $configData,
                    ContainerInterface  $container,
                    BrowserAuthService  $browserAuth,
                    DatabaseAuthService $databaseAuth,
                ) {
                    if ($configData->isLdapEnabled()) {
                        $authProvider->registerAuth($container->get(LdapAuthService::class), AuthType::Ldap);
                    }

                    if ($configData->isAuthBasicEnabled()) {
                        $authProvider->registerAuth($browserAuth, AuthType::Browser);
                    }

                    $authProvider->registerAuth($databaseAuth, AuthType::Database);

                    return $authProvider;
                }
            ),
            LoggerInterface::class => factory(function (ConfigDataInterface $configData, PathsContext $pathsContext) {
                $handlers = [];
                $handlers[] = new StreamHandler($pathsContext[Path::LOG_FILE]);

                if ($configData->isInstalled()) {
                    // Without the extension the handler throws, and with it every page, the one to turn
                    // this off included.
                    if (extension_loaded('sockets')
                        && $configData->isSyslogRemoteEnabled()
                        && $configData->getSyslogServer()
                        && $configData->getSyslogPort()
                    ) {
                        $handlers[] = new SyslogUdpHandler(
                            $configData->getSyslogServer(),
                            $configData->getSyslogPort(),
                            LOG_USER,
                            Logger::DEBUG,
                            true,
                            'syspass'
                        );
                    }

                    if ($configData->isSyslogEnabled()) {
                        $handlers[] = new MSyslogHandler('syspass');
                    }
                }

                return new Logger('syspass', $handlers);
            }),
            \GuzzleHttp\Client::class => create(\GuzzleHttp\Client::class)
                ->constructor(factory([Client::class, 'getOptions'])),
            \GuzzleHttp\ClientInterface::class => get(\GuzzleHttp\Client::class),
            LanguageInterface::class => autowire(Language::class)->constructorParameter(
                'localesPath',
                factory(
                    static fn(PathsContext $p) => $p[Path::LOCALES]
                )
            ),
            DatabaseInterface::class => autowire(Database::class),
            PhpMailerService::class => autowire(PhpMailerService::class),
            MailerInterface::class => factory([PhpMailerService::class, 'configure'])
                ->parameter(
                    'mailParams',
                    factory([Mail::class, 'getParamsFromConfig'])
                ),
            ProvidersHelper::class => factory(static function (ContainerInterface $c) {
                $configData = $c->get(ConfigDataInterface::class);

                if (!$configData->isInstalled()) {
                    return new ProvidersHelper($c->get(LogHandler::class));
                }

                return new ProvidersHelper(
                    $c->get(LogHandler::class),
                    $c->get(DatabaseHandler::class),
                    $c->get(MailEvent::class),
                    $c->get(NotificationEvent::class)
                );
            }),
            MysqlQueryFactory::class => create(MysqlQueryFactory::class),
            QueryFactory::class => get(MysqlQueryFactory::class),
            CryptInterface::class => create(Crypt::class),
            SessionKeyService::class => autowire(CryptSession::class),
            Application::class => autowire(Application::class)
                ->constructorParameter('sessionKeyService', get(SessionKeyService::class)),
            CryptPKIHandler::class => factory(static function (PathsContext $pathsContext) {
                $publicKeyPath = FileSystem::buildPath(
                    $pathsContext[Path::CONFIG],
                    CryptPKI::PUBLIC_KEY_FILE
                );

                $privateKeyPath = FileSystem::buildPath(
                    $pathsContext[Path::CONFIG],
                    CryptPKI::PRIVATE_KEY_FILE
                );

                // 'c' (create, no truncate) — NOT 'w', which truncates the key files on every
                // construction, regenerating the RSA keypair on every request and breaking the
                // PKI round-trip (browser encrypts with one public key, server decrypts with a
                // newer private key). With 'c' the keypair is generated once and then persists.
                return new CryptPKI(
                    new FileHandler($publicKeyPath, 'c'),
                    new FileHandler($privateKeyPath, 'c')
                );
            }),
            FileCacheService::class => create(FileCache::class),
            RequestBasedPasswordInterface::class => autowire(RequestBasedPassword::class),
            PhpExtensionCheckerService::class => create(PhpExtensionChecker::class),
            BackupFiles::class => factory(static function (PathsContext $pathsContext) {
                $hash = BackupFiles::buildHash();
                $appBackupFile = new BackupFileDto(BackupType::app, $hash, $pathsContext[Path::BACKUP], 'tar');
                $dbBackupFile = new BackupFileDto(BackupType::db, $hash, $pathsContext[Path::BACKUP], 'sql');

                return new BackupFiles($appBackupFile, $dbBackupFile);
            }),
            // The backup output handlers are built per-run from the target path
            // (BackupHandlersFactory), so a backup can be written to any directory
            BackupFileService::class => autowire(BackupFile::class),
            // The domain adapters (Fractal transformers the controllers inject) need
            // a base URL for the self-links they build; the generic Ports->Adapters
            // autowiring can't supply the string $baseUrl. Sub-adapters (CustomField,
            // Account*) are built internally from the parent's baseUrl.
            \SP\Domain\Category\Ports\CategoryAdapter::class =>
                autowire(\SP\Domain\Category\Adapters\Category::class)
                    ->constructorParameter('baseUrl', factory([self::class, 'adapterBaseUrl'])),
            \SP\Domain\Client\Ports\ClientAdapter::class =>
                autowire(\SP\Domain\Client\Adapters\Client::class)
                    ->constructorParameter('baseUrl', factory([self::class, 'adapterBaseUrl'])),
            \SP\Domain\Account\Ports\AccountAdapter::class =>
                autowire(\SP\Domain\Account\Adapters\Account::class)
                    ->constructorParameter('baseUrl', factory([self::class, 'adapterBaseUrl'])),
            RouteContextData::class => factory(static function (SymfonyRequest $request) {
                return RouteContext::getRouteContextData(Filter::getString($request->query->get('r', 'index/index')));
            }),
            SecureSessionService::class => autowire(SecureSession::class)
                ->constructorParameter(
                    'fileCache',
                    factory(
                        static function (
                            UuidCookieInterface $uuidCookie,
                            ConfigDataInterface $configData,
                            PathsContext        $pathsContext
                        ) {
                            return new FileCache(
                                SecureSession::getFileNameFrom(
                                    $uuidCookie,
                                    $configData->getPasswordSalt() ?? '',
                                    $pathsContext[Path::CACHE]
                                )
                            );
                        }
                    )->parameter('uuidCookie', factory([UuidCookie::class, 'factory']))
                ),
            CryptSessionHandler::class => autowire(CryptSessionHandler::class)
                ->constructorParameter('key', factory([SecureSessionService::class, 'getKey'])),
            SessionHandlerInterface::class => factory(
                function (ContainerInterface $c, ConfigDataInterface $configData) {
                    if ($configData->isEncryptSession()) {
                        return $c->get(CryptSessionHandler::class);
                    }

                    return null;
                }
            ),
            OutputHandlerInterface::class => create(OutputHandler::class),
            TemplateResolverInterface::class => autowire(TemplateResolver::class),
            // LogHandler writes to the log file (via the injected LoggerInterface/StreamHandler)
            // and satisfies FileHandlerProvider, which the Upgrade service attaches as an event
            // observer to capture upgrade progress in the log.
            FileHandlerProvider::class => autowire(LogHandler::class),
            // Registering the handler here is what makes the upgrade do anything at all. Nothing
            // else called registerUpgradeHandler(), so the service ran with an empty handler list:
            // upgrade() looped over nothing, returned normally, and the controller reported
            // "Application successfully updated" over a database it had not touched.
            UpgradeService::class => autowire(Upgrade::class)
                ->method('registerUpgradeHandler', UpgradeDatabase::class)
                ->method('registerUpgradeHandler', UpgradeConfigText::class)
                ->method('registerUpgradeHandler', UpgradeLegacySerializedData::class),
            // Bound here rather than by the context wildcard, which does not list Upgrade.
            LegacySerializedDataRepository::class => autowire(LegacySerializedDataRepositoryAdapter::class),
            UpgradeDatabase::class => autowire(UpgradeDatabase::class)
                ->constructorParameter(
                    'sqlPath',
                    factory(static fn(PathsContext $p) => $p[Path::SQL])
                ),
            AppLockHandler::class => create(AppLock::class)
                ->constructor(
                    factory(static fn(PathsContext $p) => FileSystem::buildPath($p[Path::CONFIG], '.lock'))
                )
        ];
    }

    /**
     * The base URL the domain adapters prepend to the self-links they build:
     * the configured application URL, falling back to the current web URI.
     */
    public static function adapterBaseUrl(ConfigDataInterface $configData, UriContextInterface $uriContext): string
    {
        return $configData->getApplicationUrl() ?: $uriContext->getWebUri();
    }

    /**
     * @return array<int, array{Path, string}>
     */
    private static function getPaths(string $rootPath): array
    {
        $sqlPath = FileSystem::buildPath($rootPath, 'schemas');
        $varPath = FileSystem::buildPath($rootPath, 'var');
        $resourcesPath = FileSystem::buildPath($rootPath, 'resources');
        $configPath = getFromEnv('CONFIG_PATH', FileSystem::buildPath($rootPath, 'config'));
        $logFile = getFromEnv('LOG_FILE', FileSystem::buildPath($configPath, 'syspass.log'));

        return [
            // Path::APP is the persistent application-state dir used as the backup source;
            // after dissolving app/ that is the config dir.
            [Path::APP, $configPath],
            [Path::SQL, $sqlPath],
            [Path::PUBLIC, FileSystem::buildPath($rootPath, 'public')],
            [Path::XML_SCHEMA, FileSystem::buildPath($sqlPath, 'syspass.xsd')],
            [Path::RESOURCES, $resourcesPath],
            [Path::MODULES, FileSystem::buildPath($rootPath, 'src', 'Infrastructure', 'Adapter', 'In')],
            [Path::LOCALES, FileSystem::buildPath($resourcesPath, 'locales')],
            [Path::BACKUP, FileSystem::buildPath($varPath, 'backup')],
            [Path::CACHE, FileSystem::buildPath($varPath, 'cache')],
            [Path::TMP, FileSystem::buildPath($varPath, 'temp')],
            [Path::CONFIG, $configPath],
            [Path::SQL_FILE, FileSystem::buildPath($sqlPath, 'dbstructure.sql')],
            [Path::LOG_FILE, $logFile],
            [
                Path::CONFIG_FILE,
                getFromEnv('CONFIG_FILE', FileSystem::buildPath($configPath, 'config.xml'))
            ],
            [
                Path::ACTIONS_FILE,
                getFromEnv('ACTIONS_FILE', FileSystem::buildPath($resourcesPath, 'actions.yaml'))
            ],
            [
                Path::MIMETYPES_FILE,
                getFromEnv(
                    'MIMETYPES_FILE',
                    FileSystem::buildPath($resourcesPath, 'mimetypes.yaml')
                )
            ],
        ];
    }
}
