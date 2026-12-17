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

namespace SP\Tests\Unit\Infrastructure\Http\Services;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use SP\Domain\Crypt\Hash;
use SP\Domain\Core\Crypt\CryptPKIHandler;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Http\Method;
use SP\Infrastructure\Http\Services\Request;
use SP\Tests\Support\UnitaryTestCase;
use Symfony\Component\HttpFoundation\FileBag;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\ServerBag;

/**
 * Class RequestTest
 *
 */
#[Group('unitary')]
#[AllowMockObjectsWithoutExpectations]
class RequestTest extends UnitaryTestCase
{

    private SymfonyRequest              $symfonyRequest;
    private CryptPKIHandler|MockObject $cryptPKI;
    private HeaderBag                   $headers;
    private InputBag                   $paramsGet;
    private ServerBag                  $server;
    private FileBag                    $files;

    /**
     * @throws Exception
     */
    public function testIsJson()
    {
        $this->headers->set('Accept', 'application/json');

        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertTrue($request->isJson());
    }

    private function ensureGet(): void
    {
        // A real Symfony Request defaults to GET; nothing to set.
    }

    /**
     * @throws Exception
     */
    public function testIsJsonFalse()
    {
        $this->headers->set('Accept', 'test');

        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertFalse($request->isJson());
    }

    public function testAnalyzeString()
    {
        $this->ensureGet();

        $this->paramsGet->set('test', 'a_value');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeString('test');

        $this->assertEquals('a_value', $out);
    }

    public function testAnalyzeStringWithDefault()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeString('test', 'a_default_value');

        $this->assertEquals('a_default_value', $out);
    }

    public function testGetServerPort()
    {
        $this->ensureGet();

        $this->server->set('SERVER_PORT', 1080);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals(1080, $request->getServerPort());
    }

    public function testGetServerPortWithDefault()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals(80, $request->getServerPort());
    }

    public function testAnalyzeBool()
    {
        $this->ensureGet();

        $this->paramsGet->set('test', 'True');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeBool('test');

        $this->assertTrue($out);
    }

    public function testAnalyzeBoolWithDefault()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeBool('test');

        $this->assertFalse($out);
    }

    public function testGetXForwardedData()
    {
        $host = self::$faker->domainName();
        $proto = 'http';

        $this->ensureGet();

        $this->headers->set('X-Forwarded-Host', $host);
        $this->headers->set('X-Forwarded-Proto', $proto);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $expected = [
            'host' => $host,
            'proto' => $proto,
            'for' => null
        ];

        $this->assertEquals($expected, $request->getXForwardedData());
    }

    public function testGetXForwardedDataWithEmpty()
    {
        $this->ensureGet();

        $this->headers->set('X-Forwarded-Host', '');
        $this->headers->set('X-Forwarded-Proto', '');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertNull($request->getXForwardedData());
    }

    public function testGetFile()
    {
        $this->ensureGet();

        $this->files->set('test_file', ['a' => 'file']);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $out = $request->getFile('test_file');
        $expected = ['a' => 'file'];

        $this->assertEquals($expected, $out);
    }

    public function testGetFileWithNoEntry()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $out = $request->getFile('test_file');

        $this->assertNull($out);
    }

    public function testGetMethodWithGet()
    {
        $this->ensureGet();
        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals(Method::GET, $request->getMethod());
    }

    public function testGetMethodWithPost()
    {
        $this->ensurePost();
        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals(Method::POST, $request->getMethod());
    }

    private function ensurePost(): void
    {
        $this->server->set('REQUEST_METHOD', 'POST');
    }

    public function testGetClientAddressFromServer()
    {
        $address = self::$faker->ipv4();

        $this->server->set('REMOTE_ADDR', $address);

        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $this->assertEquals($address, $request->getClientAddress());
    }

    public function testGetClientAddressWithForwarded()
    {
        $address = self::$faker->ipv4();
        $domain = self::$faker->domainName();

        $this->server->set('REMOTE_ADDR', 'test');

        $this->ensureGet();

        $this->headers->set('Forwarded', sprintf('for=%s;host=%s;proto=https', $address, $domain));

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals($address, $request->getClientAddress());
    }

    public function testGetClientAddressWithForwardedFor()
    {
        $address = self::$faker->ipv4();

        $this->server->set('REMOTE_ADDR', 'test');

        $this->ensureGet();

        $this->headers->set('X-Forwarded-For', sprintf('%s,', $address));

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals($address, $request->getClientAddress());
    }

    public function testGetClientAddressWithForwardedForFull()
    {
        $addresses = sprintf('%s,%s', self::$faker->ipv4(), self::$faker->ipv6());

        $this->ensureGet();

        $this->headers->set('X-Forwarded-For', $addresses);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals($addresses, $request->getClientAddress(true));
    }

    public function testGetServer()
    {
        $this->ensureGet();

        $this->server->set('test', 123);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->getServer('test');

        self::assertEquals('123', $out);
    }

    public function testGetServerWithoutEntry()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->getServer('test');

        self::assertEmpty($out);
    }

    public function testAnalyzeArray()
    {
        $this->ensureGet();

        $this->paramsGet->set('test', ['a' => 'test', 'b' => 1]);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeArray('test');

        $this->assertEquals(['a' => 'test', 'b' => 1], $out);
    }

    public function testAnalyzeArrayWithDefault()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeArray('test', null, ['c' => 'test', 'd' => 1]);

        $this->assertEquals(['c' => 'test', 'd' => 1], $out);
    }

    public function testAnalyzeArrayWithMapper()
    {
        $mapper = static fn(array $items) => array_map('strtoupper', $items);

        $this->ensureGet();

        $this->paramsGet->set('test', ['a' => 'a_test', 'b' => 1]);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeArray('test', $mapper);

        $this->assertEquals(['a' => 'A_TEST', 'b' => 1], $out);
    }

    public function testGetForwardedData()
    {
        $address = self::$faker->ipv4();
        $domain = self::$faker->domainName();

        $this->server->set('REMOTE_ADDR', 'test');

        $this->ensureGet();

        $this->headers->set('Forwarded', sprintf('for=%s;host=%s;proto=https', $address, $domain));

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $expected = [
            'host' => $domain,
            'proto' => 'https',
            'for' => [$address],
        ];

        $this->assertEquals($expected, $request->getForwardedData());
    }

    public function testGetForwardedDataWhitEmptyHost()
    {
        $this->server->set('REMOTE_ADDR', 'test');

        $this->ensureGet();

        $this->headers->set('Forwarded', sprintf('for=%s;proto=https', self::$faker->ipv4()));

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertNull($request->getForwardedData());
    }

    public function testGetForwardedDataWhitEmptyProto()
    {
        $this->server->set('REMOTE_ADDR', 'test');

        $this->ensureGet();

        $this->headers->set('Forwarded', sprintf('host=%s;for=192.168.0.1', self::$faker->domainName()));

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertNull($request->getForwardedData());
    }

    public function testCheckReload()
    {
        $this->ensureGet();

        $this->headers->set('Cache-Control', 'max-age=0');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertTrue($request->checkReload());
    }

    public function testCheckReloadFalse()
    {
        $this->ensureGet();

        $this->headers->set('Cache-Control', 'test');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertFalse($request->checkReload());
    }

    public function testAnalyzeEmail()
    {
        $this->ensureGet();

        $this->paramsGet->set('test', 'me@email.com');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeEmail('test');

        $this->assertEquals('me@email.com', $out);
    }

    public function testAnalyzeEmailWithDefault()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeEmail('test', 'another@email.com');

        $this->assertEquals('another@email.com', $out);
    }

    public function testAnalyzeInt()
    {
        $this->ensureGet();

        $this->paramsGet->set('test', 123);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeInt('test');

        $this->assertEquals(123, $out);
    }

    public function testAnalyzeIntWithDefault()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeInt('test', 456);

        $this->assertEquals(456, $out);
    }

    /**
     * A present-but-unparseable value must fall back to the default too — otherwise callers
     * asking for "an int or 456" get null, which then hits their non-nullable int parameters.
     */
    #[DataProvider('unparseableIntProvider')]
    public function testAnalyzeIntWithUnparseableValueUsesDefault(string $value)
    {
        $this->ensureGet();

        $this->paramsGet->set('test', $value);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertSame(456, $request->analyzeInt('test', 456));
    }

    public static function unparseableIntProvider(): array
    {
        return [['abc'], [''], ['   ']];
    }

    /**
     * With no default there is nothing to fall back to, so null is still the right answer —
     * the callers that omit it rely on that to drive their own validation.
     */
    public function testAnalyzeIntWithUnparseableValueAndNoDefaultIsNull()
    {
        $this->ensureGet();

        $this->paramsGet->set('test', 'abc');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertNull($request->analyzeInt('test'));
    }

    public function testIsHttps()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertFalse($request->isHttps());
    }

    public function testGetRequest()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals($this->symfonyRequest, $request->getRequest());
    }

    public function testIsAjaxWithHeader()
    {
        $this->ensureGet();

        $this->headers->set('X-Requested-With', 'XMLHttpRequest');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertTrue($request->isAjax());
    }

    public function testIsAjaxWithQueryParameter()
    {
        $this->ensureGet();

        $this->headers->set('X-Requested-With', 'test');

        $this->paramsGet->set('isAjax', 1);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertTrue($request->isAjax());
    }

    public function testIsAjaxFalse()
    {
        $this->ensureGet();

        $this->headers->set('X-Requested-With', 'test');

        $this->paramsGet->set('isAjax', 0);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertFalse($request->isAjax());
    }

    public function testAnalyzeEncrypted()
    {
        $this->ensureGet();

        $this->paramsGet->set('test', base64_encode('value_encrypted'));

        $this->cryptPKI
            ->expects(self::once())
            ->method('decryptRSA')
            ->with('value_encrypted')
            ->willReturn('value');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $out = $request->analyzeEncrypted('test');

        $this->assertEquals('value', $out);
    }

    public function testAnalyzeEncryptedWithDecryptToNull()
    {
        $this->ensureGet();

        $this->paramsGet->set('test', 'value_encrypted');

        $this->cryptPKI
            ->expects(self::once())
            ->method('decryptRSA')
            ->with(self::anything())
            ->willReturn(null);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $out = $request->analyzeEncrypted('test');

        $this->assertEquals('value_encrypted', $out);
    }

    /**
     * Scripted (non-PKI) install fallback: the raw value must come back
     * unmangled — no htmlspecialchars, no trim — so a password with special
     * chars or edge whitespace hashes to what the browser later sends.
     */
    public function testAnalyzeEncryptedFallbackPreservesRawValue()
    {
        $this->ensureGet();

        $raw = " p@ss&<>'\"word ";
        $this->paramsGet->set('test', $raw);

        $this->cryptPKI
            ->expects(self::once())
            ->method('decryptRSA')
            ->willReturn(null);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertSame($raw, $request->analyzeEncrypted('test'));
    }

    public function testAnalyzeEncryptedWithWrongParam()
    {
        $this->ensureGet();

        $this->cryptPKI->expects(self::never())->method('decryptRSA');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $out = $request->analyzeEncrypted('test');

        $this->assertEmpty($out);
    }

    public function testAnalyzeEncryptedWithException()
    {
        $this->ensureGet();

        $this->paramsGet->set('test', 'value_encrypted');

        $this->cryptPKI
            ->expects(self::once())
            ->method('decryptRSA')
            ->willThrowException(new RuntimeException());

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $out = $request->analyzeEncrypted('test');

        $this->assertEquals('value_encrypted', $out);
    }

    /**
     * @throws SPException
     */
    public function testVerifySignature()
    {
        // A valid signature must verify without throwing; the method returns void.
        self::expectNotToPerformAssertions();

        $params = [
            'a' => 1,
            'b' => 2,
            'c' => 3
        ];
        // Signed URLs are built by Uri::getUriSigned as "key=urlencode(value)" joined by '&';
        // the signature is computed over that same string (see Request::verifySignature).
        $signature = Hash::signMessage(
            implode('&', array_map(static fn($k, $v) => $k . '=' . urlencode((string)$v), array_keys($params), $params)),
            'a_key'
        );

        $this->ensureGet();

        foreach ($params as $key => $value) {
            $this->paramsGet->set($key, $value);
        }

        $this->paramsGet->set('h', $signature);

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $request->verifySignature('a_key');
    }

    /**
     * @throws SPException
     */
    public function testVerifySignatureWithParam()
    {
        // A valid signature must verify without throwing; the method returns void.
        self::expectNotToPerformAssertions();

        $signature = Hash::signMessage('a_value', 'a_key');

        $this->ensureGet();

        $this->paramsGet->set('h', $signature);
        $this->paramsGet->set('test', 'a_value');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $request->verifySignature('a_key', 'test');
    }

    /**
     * @throws SPException
     */
    public function testVerifySignatureWithoutHash()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->expectException(SPException::class);
        $this->expectExceptionMessage('URI string altered');

        $request->verifySignature('a_key');
    }

    public function testGetForwardedFor()
    {
        $addresses = [
            self::$faker->ipv4(),
            self::$faker->ipv6()
        ];

        $this->ensureGet();

        $this->headers->set('Forwarded', sprintf('for=%s,for=%s', $addresses[0], $addresses[1]));

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals($addresses, $request->getForwardedFor());
    }

    public function testGetForwardedForWithXForwarded()
    {
        $addresses = [
            self::$faker->ipv4(),
            self::$faker->ipv6()
        ];

        $this->ensureGet();

        $this->headers->set('X-Forwarded-For', sprintf('%s,%s', $addresses[0], $addresses[1]));

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals($addresses, $request->getForwardedFor());
    }

    public function testGetForwardedForFail()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertNull($request->getForwardedFor());
    }

    public function testAnalyzeUnsafeString()
    {
        $this->ensureGet();

        $this->paramsGet->set('test', 'me@email.com');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeUnsafeString('test');

        $this->assertEquals('me@email.com', $out);
    }

    public function testAnalyzeUnsafeStringWithDefault()
    {
        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->analyzeUnsafeString('test', 'another@email.com');

        $this->assertEquals('another@email.com', $out);
    }

    public function testGetSecureAppPath()
    {
        $appRoot = preg_replace('#\w+://#', '', REAL_APP_ROOT) . '/public/js';

        $path = '/../../public/js/app.min.js';

        $out = Request::getSecureAppPath($path, $appRoot);

        $this->assertEquals($appRoot . '/app.min.js', $out);
    }

    public function testGetSecureAppPathWithUnknownFile()
    {
        $path = '../../opt/project/index.test';

        $out = Request::getSecureAppPath($path);

        $this->assertEmpty($out);
    }

    public function testGetSecureAppPathWhithWrongBase()
    {
        $path = '../../opt/project/index.test';

        $out = Request::getSecureAppPath($path, '/tmp');

        $this->assertEmpty($out);
    }

    public function testGetHttpHost()
    {
        $address = self::$faker->ipv4();
        $domain = self::$faker->domainName();

        $this->ensureGet();

        $this->headers->set('Forwarded', sprintf('for=%s;host=%s;proto=https', $address, $domain));

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals(sprintf('https://%s', $domain), $request->getHttpHost());
    }

    public function testGetHttpHostWithXForwarded()
    {
        $domain = self::$faker->domainName();

        $this->ensureGet();

        // No (empty) RFC-7239 Forwarded header, so getHttpHost falls back to the
        // de-facto X-Forwarded-* headers for proto + host.
        $this->headers->set('X-Forwarded-Host', $domain);
        $this->headers->set('X-Forwarded-Proto', 'https');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        $this->assertEquals(sprintf('https://%s', $domain), $request->getHttpHost());
    }

    public function testGetHttpHostWithXForwardedWithServer()
    {
        $domain = self::$faker->domainName();

        $this->server->set('HTTP_HOST', $domain);

        $this->ensureGet();

        $request = new Request($this->symfonyRequest, $this->cryptPKI);

        /** @noinspection HttpUrlsUsage */
        $this->assertEquals(sprintf('http://%s', $domain), $request->getHttpHost());
    }

    public function testGetHeader()
    {
        $this->ensureGet();

        $this->headers->set('test', 'a_value');

        $request = new Request($this->symfonyRequest, $this->cryptPKI);
        $out = $request->getHeader('test');

        $this->assertEquals('a_value', $out);
    }

    public function testGetSecureAppFile()
    {
        $appRoot = preg_replace('#\w+://#', '', REAL_APP_ROOT) . '/public/js';

        $path = '/../../public/js/app.min.js';

        $out = Request::getSecureAppFile($path, $appRoot);

        $this->assertEquals('app.min.js', $out);
    }

    public function testGetSecureAppFileWithUnknownFile()
    {
        $path = '../../opt/project/index.test';

        $out = Request::getSecureAppFile($path);

        $this->assertEquals('', $out);
    }

    public function testGetSecureAppFileWithWrongBase()
    {
        $path = '../../opt/project/index.php';

        $out = Request::getSecureAppFile($path, '/tmp');

        $this->assertEquals('', $out);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Symfony 8.1 made Request's bag properties hooked typed properties that
        // can no longer be set on a mock; use a real Request and expose its real,
        // mutable bags to the tests.
        $this->symfonyRequest = new SymfonyRequest();
        $this->cryptPKI = $this->createMock(CryptPKIHandler::class);

        $this->headers = $this->symfonyRequest->headers;
        $this->paramsGet = $this->symfonyRequest->query;
        $this->server = $this->symfonyRequest->server;
        $this->files = $this->symfonyRequest->files;
    }

    /**
     * A host can have a dash and a port, and with a port the standard has it quoted.
     */
    #[TestWith(['pass.my-company.com', 'pass.my-company.com'])]
    #[TestWith(['"pass.my-company.com:8443"', 'pass.my-company.com:8443'])]
    #[TestWith(['"[2001:db8::1]:8443"', '[2001:db8::1]:8443'])]
    public function testGetForwardedDataReadsTheWholeHost(string $sent, string $expected)
    {
        $this->ensureGet();
        $this->headers->set('Forwarded', sprintf('for=192.0.2.1;host=%s;proto=https', $sent));

        $this->assertSame(
            $expected,
            (new Request($this->symfonyRequest, $this->cryptPKI))->getForwardedData()['host']
        );
    }

    /**
     * Only an address is taken from the headers: they hold whatever the client sends, and the
     * event log has room for an address and no more.
     */
    #[TestWith(['X-Forwarded-For', '2001:db8::1', '2001:db8::1'])]
    #[TestWith(['X-Forwarded-For', '203.0.113.7:51234, 10.0.0.1', '203.0.113.7'])]
    #[TestWith(['X-Forwarded-For', 'aaaaaaaaaabbbbbbbbbbccccccccccddddddddddeeeeeeeeee', '192.0.2.1'])]
    #[TestWith(['X-Forwarded-For', 'unknown, 203.0.113.7', '203.0.113.7'])]
    #[TestWith(['Forwarded', 'for=_hidden;proto=https', '192.0.2.1'])]
    public function testGetClientAddressIsAlwaysAnAddress(string $header, string $sent, string $expected)
    {
        $this->ensureGet();
        $this->server->set('REMOTE_ADDR', '192.0.2.1');
        $this->headers->set($header, $sent);

        $this->assertSame($expected, (new Request($this->symfonyRequest, $this->cryptPKI))->getClientAddress());
    }
}
