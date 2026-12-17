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

namespace SP\Application\Export\Services;

use SP\Domain\Export\Services\XmlTrait;
use SP\Domain\Export\Services\VerifyResult;

use DOMDocument;
use DOMElement;
use DOMXPath;
use SP\Application\Application;
use SP\Domain\Crypt\Hash;
use SP\Domain\Common\Providers\Version;
use SP\Domain\Common\Services\Service;
use SP\Domain\Common\Services\ServiceException;
use SP\Domain\Core\Crypt\CryptInterface;
use SP\Domain\Core\Exceptions\CryptException;
use SP\Application\Export\Ports\XmlVerifyService;

use function SP\__u;

/**
 * Class XmlVerify
 *
 * Verify a sysPass exported file format
 */
final class XmlVerify extends Service implements XmlVerifyService
{
    use XmlTrait;

    private const NODES           = ['Category', 'Client', 'Tag', 'Account'];
    private const XML_MIN_VERSION = [2, 1, 0, 0];
    private readonly DOMDocument $document;

    public function __construct(
        Application                     $application,
        private readonly CryptInterface $crypt,
        private readonly string $schema
    ) {
        parent::__construct($application);

        $this->document = new DOMDocument('1.0', 'UTF-8');
    }

    /**
     * @param string $xmlFile
     * @param string|null $password
     * @return VerifyResult
     * @throws ServiceException
     */
    public function verify(string $xmlFile, ?string $password = null): VerifyResult
    {
        $self = clone $this;

        // Same rule as XmlExport::export(), which this verifies the output of: only null and the
        // empty string mean "there is no password". Asking empty() here made "0" verify a file as
        // unencrypted, agreeing with the export that had just silently written it that way.
        $password = ($password === null || $password === '') ? null : $password;

        $self->setup($xmlFile);
        $self->validateSchema();

        $version = $self->getXmlVersion();

        self::checkVersion($version);

        $key = $password ?? sha1($self->config->getConfigData()->getPasswordSalt() ?? '');

        if (!self::checkXmlHash($self->document, $key)) {
            throw ServiceException::error(__u('Error while checking integrity hash'));
        }

        if ($password !== null) {
            $self->checkPassword($password);
            $self->processEncrypted($password);
        }

        return new VerifyResult($version, $self->detectEncrypted(), $self->countItemNodes());
    }

    /**
     * @throws ServiceException
     */
    private function setup(string $file): void
    {
        $previous = libxml_use_internal_errors(true);

        try {
            if (!$this->document->load($file, LIBXML_NOBLANKS)) {
                $error = libxml_get_last_error();
                throw ServiceException::error('Unable to load XML file', $error->message);
            }
        } finally {
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @throws ServiceException
     */
    private function validateSchema(): void
    {
        $previous = libxml_use_internal_errors(true);

        try {
            if (!$this->document->schemaValidate($this->schema)) {
                $error = libxml_get_last_error();
                throw ServiceException::error('Invalid XML schema', $error->message);
            }
        } finally {
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Get the XML version
     */
    private function getXmlVersion(): string
    {
        return (new DOMXPath($this->document))->query('/Root/Meta/Version')->item(0)->nodeValue;
    }

    /**
     * @throws ServiceException
     */
    private static function checkVersion(string $version): void
    {
        if (Version::checkVersion($version, [self::XML_MIN_VERSION])) {
            throw ServiceException::error(
                sprintf(
                    'Sorry, this XML version is not compatible. Please use >= %s',
                    implode('.', array_slice(self::XML_MIN_VERSION, 0, 2))
                )
            );
        }
    }

    /**
     * Get the XML version
     */
    public static function checkXmlHash(DOMDocument $document, string $key): bool
    {
        $xpath = new DOMXPath($document);
        $hash = $xpath->query('/Root/Meta/Hash')->item(0)?->nodeValue;
        $sign = $xpath->query('/Root/Meta/Hash/@sign')->item(0)?->nodeValue;

        if (!empty($hash) && !empty($sign)) {
            return Hash::checkMessage($hash, $key, $sign);
        }

        return $hash !== null && $hash === self::generateHashFromNodes($document);
    }

    /**
     * @throws ServiceException
     */
    private function checkPassword(string $password): void
    {
        $hash = $this->document
            ->getElementsByTagName('Encrypted')
            ->item(0)
            ?->getAttribute('hash');

        if (empty($hash) || !Hash::checkHashKey($password, $hash)) {
            throw ServiceException::error(__u('Wrong encryption password'));
        }
    }

    /**
     * Process the encrypted data and then build the unencrypted DOM
     *
     * @throws ServiceException
     */
    private function processEncrypted(string $password): DOMDocument
    {
        $dataNodes = (new DOMXPath($this->document))->query('/Root/Encrypted/Data');

        /** @var DOMElement $node */
        foreach ($dataNodes as $node) {
            $data = self::ciphertextFrom($node->nodeValue ?? '');

            try {
                $xmlDecrypted = $this->crypt->decrypt($data, $node->getAttribute('key'), $password);
            } catch (CryptException $e) {
                throw ServiceException::error(__u('Wrong encryption password'), null, $e->getCode(), $e);
            }

            $newXmlData = new DOMDocument('1.0', 'UTF-8');

            if (!$newXmlData->loadXML($xmlDecrypted)) {
                throw ServiceException::error(__u('Error loading XML data'));
            }

            $this->document
                ->documentElement
                ->appendChild($this->document->importNode($newXmlData->documentElement, true));
        }

        // Remove the encrypted data after processing
        $this->document->documentElement->removeChild($dataNodes->item(0)->parentNode);

        // Validate XML schema again after processing the encrypted data
        $this->validateSchema();

        return $this->document;
    }

    /**
     * Check whether encrypted data exists
     */
    private function detectEncrypted(): bool
    {
        return $this->document->getElementsByTagName('Encrypted')->length > 0;
    }

    /**
     * @return int[]
     */
    private function countItemNodes(): array
    {
        $result = [];

        foreach (self::NODES as $node) {
            $result[$node] = $this->document->getElementsByTagName($node)->length;
        }

        return $result;
    }

    /**
     * The encrypted text of a <Data> node, whichever way it was written
     *
     * It is hexadecimal, and sysPass 3 wraps it in base64. Which one it is shows in the text: telling
     * it by the version left out the 3.2 releases, whose exports could not be read.
     */
    public static function ciphertextFrom(string $value): string
    {
        $decoded = base64_decode(trim($value), true);

        return $decoded !== false && ctype_xdigit($decoded) ? $decoded : $value;
    }
}
