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

namespace SP\Infrastructure\Http\Services;

use Exception;
use SP\Domain\Crypt\Hash;
use SP\Domain\Common\Providers\Filter;
use SP\Domain\Core\Crypt\CryptPKIHandler;
use SP\Domain\Core\Exceptions\SPException;
use SP\Infrastructure\Http\Header;
use SP\Domain\Http\Method;
use SP\Domain\Http\Ports\RequestService;
use SP\Domain\File\FileSystem;
use SP\Infrastructure\Util\Util;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use function SP\logger;
use function SP\processException;

/**
 * Class Request
 */
class Request implements RequestService
{
    /**
     * @var string[] Directories that are safe to include
     */
    public const SECURE_DIRS = ['css', 'js'];

    private HeaderBag $headers;
    /** @var InputBag<string> */
    private InputBag  $params;
    private Method $method;
    private ?bool  $https = null;

    /**
     * Request constructor.
     */
    public function __construct(private readonly SymfonyRequest $request, private readonly CryptPKIHandler $cryptPKI)
    {
        $this->headers = $this->request->headers;
        // Any other method is for the router to refuse. Failing here ended the request before there
        // was an answer to give, which reached the caller as an empty page.
        $this->method = Method::tryFrom($this->request->getMethod()) ?? Method::GET;
        $this->params = $this->getParamsForMethod();
        $this->detectHttps();
    }

    /**
     * @return InputBag<string>
     */
    private function getParamsForMethod(): InputBag
    {
        return match ($this->method) {
            Method::GET, Method::DELETE => $this->request->query,
            Method::POST, Method::PUT => $this->request->request
        };
    }

    /**
     * Detects if the connection is done through HTTPS
     */
    private function detectHttps(): void
    {
        $server = $this->request->server;

        $this->https = Util::boolval($server->get('HTTPS', 'off'))
                       || (int)$server->get('SERVER_PORT', 0) === 443;
    }

    /**
     * Return a safe file name
     */
    public static function getSecureAppFile(string $file, ?string $base = null): string
    {
        return basename(self::getSecureAppPath($file, $base));
    }

    /**
     * Return a safe path for
     */
    public static function getSecureAppPath(string $path, ?string $base = null): string
    {
        if ($base === null) {
            $base = APP_ROOT;
        } elseif (!in_array(basename($base), self::SECURE_DIRS, true)) {
            return '';
        }

        $realPath = realpath(FileSystem::buildPath($base, $path));

        if ($realPath === false || !str_starts_with($realPath, $base)) {
            return '';
        }

        return $realPath;
    }

    public function getClientAddress(bool $fullForwarded = false): string
    {
        $forwarded = $this->getForwardedFor();

        if ($forwarded !== null) {
            return $fullForwarded
                ? implode(',', $forwarded)
                : $forwarded[0];
        }

        return (string)$this->request->server->get('REMOTE_ADDR', '');
    }

    /**
     * @return string[]|null
     */
    public function getForwardedFor(): ?array
    {
        // eg: Forwarded: by=<identifier>; for=<identifier>; host=<host>; proto=<http|https>
        // Forwarded: for=12.34.56.78;host=example.com;proto=https,for=23.45.67.89
        $forwarded = $this->headers->get(Header::HTTP_FORWARDED->value);

        if ($forwarded !== null
            && preg_match_all(
                '/for="?\[?([\w.:]+)]?"?/',
                $forwarded,
                $matches
            )
        ) {
            $addresses = self::onlyAddresses($matches[1]);

            if ($addresses !== []) {
                return $addresses;
            }
        }

        // eg: X-Forwarded-For: 192.0.2.43, 2001:db8:cafe::17
        $xForwarded = $this->headers->get(Header::HTTP_X_FORWARDED_FOR->value);

        if ($xForwarded !== null) {
            $matches = preg_split(
                '/(?<=\w)+,\s?/',
                $xForwarded,
                -1,
                PREG_SPLIT_NO_EMPTY
            );

            $addresses = self::onlyAddresses($matches ?: []);

            if ($addresses !== []) {
                return $addresses;
            }
        }

        return null;
    }

    /**
     * The values that are IP addresses, without the port some proxies add to them
     *
     * The header is whatever the client sent. Any other text used to be taken for an address too,
     * and one longer than the column of the event log made the log skip the event.
     *
     * @param string[] $values
     *
     * @return string[]
     */
    private static function onlyAddresses(array $values): array
    {
        return array_values(
            array_filter(
                array_map(
                    static fn(string $value) => preg_replace('/^(\d+(?:\.\d+){3}):\d+$/', '$1', trim($value)) ?? '',
                    $values
                ),
                static fn(string $value) => filter_var($value, FILTER_VALIDATE_IP) !== false
            )
        );
    }

    /**
     * Check whether the page is being reloaded
     */
    public function checkReload(): bool
    {
        return $this->headers->get(Header::CACHE_CONTROL->value) === 'max-age=0';
    }

    public function analyzeEmail(string $param, ?string $default = null): ?string
    {
        if (!$this->params->has($param)) {
            return $default;
        }

        return Filter::getEmail($this->params->get($param));
    }

    /**
     * Analyze an encrypted value and return it decrypted
     */
    public function analyzeEncrypted(string $param): ?string
    {
        if (!$this->params->has($param)) {
            return null;
        }

        // Read the RAW value, not Filter::getString() (htmlspecialchars + trim):
        // that's harmless for base64 PKI ciphertext but corrupts the scripted-install
        // fallback below — a raw password with & < > or edge whitespace would be
        // mangled before hashing, then never match the PKI-decrypted login value.
        $encryptedData = (string)$this->params->get($param);

        try {
            $clearData = $this->cryptPKI->decryptRSA(base64_decode($encryptedData));

            if ($clearData === null) {
                logger('No RSA encrypted data from request');

                return $encryptedData;
            }

            return $clearData;
        } catch (Exception $e) {
            processException($e);

            return $encryptedData;
        }
    }

    public function analyzeString(string $param, ?string $default = null): ?string
    {
        if (!$this->params->has($param)) {
            return $default;
        }

        return Filter::getString($this->params->get($param));
    }

    public function analyzeUnsafeString(string $param, ?string $default = null): ?string
    {
        if (!$this->params->has($param)) {
            return $default;
        }

        return Filter::getRaw($this->params->get($param));
    }

    /**
     * @param string $param
     * @param callable|null $mapper
     * @param mixed $default
     *
     * @return mixed[]|null
     */
    public function analyzeArray(
        string $param,
        ?callable $mapper = null,
        mixed $default = null
    ): ?array {
        if (!$this->params->has($param)) {
            return $default;
        }

        $requestValue = $this->params->all()[$param] ?? null;

        if (is_array($requestValue)) {
            if ($mapper !== null) {
                return $mapper($requestValue);
            }

            return Filter::getArray($requestValue);
        }

        return $default;
    }

    /**
     * Check whether the request is in JSON format
     */
    public function isJson(): bool
    {
        return str_contains($this->headers->get(Header::ACCEPT->value, ''), Header::ACCEPT_JSON->value);
    }

    /**
     * Check whether the request is an Ajax request
     */
    public function isAjax(): bool
    {
        return $this->headers->get(Header::X_REQUESTED_WITH->value) === 'XMLHttpRequest'
               || $this->analyzeInt('isAjax', 0) === 1;
    }

    public function analyzeInt(string $param, ?int $default = null): ?int
    {
        if (!$this->params->has($param)) {
            return $default;
        }

        // Filter::getInt() yields null for anything it can't read as an int ("abc", ""), so a
        // present-but-unusable value has to fall back to $default too. A caller writing
        // analyzeInt('mail_port', 25) is asking for an int or 25; handing it null instead only
        // pushes the failure into the non-nullable int parameters these values feed.
        return Filter::getInt($this->params->get($param)) ?? $default;
    }

    /**
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int|null}|mixed[]|null
     */
    public function getFile(string $file): ?array
    {
        $uploaded = $this->request->files->get($file);

        if ($uploaded instanceof UploadedFile) {
            return [
                'name' => $uploaded->getClientOriginalName(),
                'type' => $uploaded->getClientMimeType(),
                'tmp_name' => $uploaded->getPathname(),
                'error' => $uploaded->getError(),
                'size' => $uploaded->getSize(),
            ];
        }

        return is_array($uploaded) ? $uploaded : null;
    }

    public function analyzeBool(string $param, ?bool $default = null): bool
    {
        if (!$this->params->has($param)) {
            return (bool)$default;
        }

        return Util::boolval($this->params->get($param));
    }

    /**
     * @param string $key
     * @param string|null $param Checks the signature only for the given param
     *
     * @throws SPException
     */
    public function verifySignature(string $key, ?string $param = null): void
    {
        $result = false;
        $hash = $this->params->get('h');

        if ($hash !== null) {
            // Strips out the hash param from the URI to get the
            // route which will be checked against the computed HMAC
            if ($param === null) {
                $params = array_merge($this->request->query->all(), $this->request->request->all());
                unset($params['h']);
                // Must mirror Uri::getUriSigned(): `key=urlencode(value)` joined by '&'
                // (not the bare values), or the HMAC never matches.
                $uri = implode('&', array_map(
                    static fn($name, $value) => sprintf('%s=%s', $name, urlencode((string)$value)),
                    array_keys($params),
                    $params
                ));
            } else {
                $uri = $this->params->get($param, '');
            }

            $result = Hash::checkMessage($uri, $key, $hash);
        }

        if ($result === false) {
            throw new SPException(
                'URI string altered',
                SPException::ERROR,
                null,
                1
            );
        }
    }

    /**
     * Returns the URI used by the browser and checks for the protocol used
     *
     * @see https://tools.ietf.org/html/rfc7239#section-7.5
     */
    public function getHttpHost(): string
    {
        // Check in style of RFC 7239 otherwise the deprecated standard
        $forwarded = $this->getForwardedData() ?? $this->getXForwardedData();

        if (null !== $forwarded) {
            return strtolower(sprintf('%s://%s', $forwarded['proto'], $forwarded['host']));
        }

        return $this->getHttpHostIgnoringForwarding();
    }

    /**
     * The host this request actually arrived at, without consulting the forwarded headers.
     *
     * Those headers are supplied by whoever made the request — nothing here calls
     * `setTrustedProxies()` — so `getHttpHost()` answers whatever a caller asks it to. That is
     * acceptable for a URL the same caller is about to be shown, and not for one that is mailed to
     * somebody else with a one-time token in it.
     */
    public function getHttpHostIgnoringForwarding(): string
    {
        /** @noinspection HttpUrlsUsage */
        $protocol = 'http://';

        // We got called directly
        if ($this->https) {
            $protocol = 'https://';
        }

        return sprintf('%s%s', $protocol, $this->request->server->get('HTTP_HOST'));
    }

    /**
     * Return forward data per RFC 7239
     *
     * @return array{host: string, proto: string, for: string[]|null}|null
     * @see https://tools.ietf.org/html/rfc7239#section-7.5
     */
    public function getForwardedData(): ?array
    {
        $forwarded = $this->getHeader(Header::HTTP_FORWARDED->value);

        // Check in style of RFC 7239
        if (!empty($forwarded)
            && preg_match_all(
                '/proto=(?P<proto>(\w+))|host="?(?P<host>[\w.:\[\]\-]+)"?/i',
                $forwarded,
                $matches
            )
        ) {
            $mapper = static fn(array $values): string => (string)current(
                array_filter($values, static fn(mixed $value) => !empty($value))
            );

            $data = [
                'host' => $mapper($matches['host']),
                'proto' => $mapper($matches['proto']),
                'for' => $this->getForwardedFor(),
            ];

            // Check if protocol and host are not empty
            if (!empty($data['proto']) && !empty($data['host'])) {
                return $data;
            }
        }

        return null;
    }

    public function getHeader(string $header): string
    {
        return $this->headers->get($header, '');
    }

    /**
     * Return x-forward data
     *
     * @return array{host: string, proto: string, for: string[]|null}|null
     */
    public function getXForwardedData(): ?array
    {
        $clean = static fn(string $value) => trim(str_replace('"', '', $value));

        $forwardedHost = $clean($this->getHeader(Header::HTTP_X_FORWARDED_HOST->value));
        $forwardedProto = $clean($this->getHeader(Header::HTTP_X_FORWARDED_PROTO->value));

        // Check (deprecated) de facto standard
        if (!empty($forwardedHost) && !empty($forwardedProto)) {
            return [
                'host' => $forwardedHost,
                'proto' => $forwardedProto,
                'for' => $this->getForwardedFor(),
            ];
        }

        return null;
    }

    public function getMethod(): Method
    {
        return $this->method;
    }

    public function isHttps(): ?bool
    {
        return $this->https;
    }

    public function getServerPort(): int
    {
        return (int)$this->request->server->get('SERVER_PORT', 80);
    }

    public function getRequest(): SymfonyRequest
    {
        return $this->request;
    }

    public function getServer(string $key): string
    {
        return (string)$this->request->server->get($key, '');
    }
}
