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

namespace SP\Domain\Common\Providers;

use GdImage;
use SP\Domain\Core\Exceptions\InvalidImageException;
use SP\Domain\Core\Exceptions\SPException;
use SP\Domain\Core\PhpExtensionCheckerService;
use SP\Domain\Image\Ports\ImageService;

use function SP\__u;
use function SP\processException;

/**
 * Class Image
 */
final class Image implements ImageService
{
    private const IMAGE_WIDTH = 48;
    private const TMP_PREFFIX = 'syspass';

    public function __construct(
        PhpExtensionCheckerService $checker,
        private readonly string    $font,
        private readonly string    $tempPath
    ) {
        $checker->checkGd(true);
    }

    /**
     * @inheritDoc
     * @throws InvalidImageException
     * @throws SPException
     */
    public function createThumbnail(string $image): string
    {
        $im = @imagecreatefromstring($image);

        if ($im === false) {
            throw InvalidImageException::error(__u('Invalid image'));
        }

        $width = imagesx($im);
        $height = imagesy($im);

        // At least one pixel: a very wide, very short image (a banner strip, a spacer) scales to a
        // height of zero, and imagecreatetruecolor() throws a ValueError for that rather than
        // returning false — which would escape as an unhandled error from an ordinary upload.
        $newHeight = max(1, (int)floor($height * (self::IMAGE_WIDTH / $width)));

        if (($tempImage = imagecreatetruecolor(self::IMAGE_WIDTH, $newHeight)) === false) {
            throw SPException::error(__u('Unable to create image'));
        }

        imagecopyresized($tempImage, $im, 0, 0, 0, 0, self::IMAGE_WIDTH, $newHeight, $width, $height);

        return $this->createPngImage($tempImage);
    }

    /**
     * @throws SPException
     */
    private function createPngImage(GdImage $gdImage): string
    {
        if (($tmpFile = tempnam($this->tempPath, self::TMP_PREFFIX)) !== false
            && imagepng($gdImage, $tmpFile)
        ) {
            try {
                $contents = file_get_contents($tmpFile);

                if ($contents === false) {
                    throw SPException::error(__u('Unable to create image'));
                }

                return base64_encode($contents);
            } finally {
                @unlink($tmpFile);
            }
        }

        throw SPException::error(__u('Unable to create image'));
    }

    /**
     * @inheritDoc
     */
    public function convertText(string $text): false|string
    {
        try {
            // At least one pixel: an account's login is optional, and an empty text asks for a canvas
            // of no width, which imagecreatetruecolor() answers with a ValueError rather than false.
            $width = max(1, strlen($text) * 10);

            if (($im = @imagecreatetruecolor($width, 30)) === false
                || ($bgColor = imagecolorallocate($im, 245, 245, 245)) === false
                || ($fgColor = imagecolorallocate($im, 128, 128, 128)) === false
            ) {
                throw SPException::error(__u('Unable to create image'));
            }

            imagefilledrectangle($im, 0, 0, $width, 30, $bgColor);

            if (imagefttext($im, 10, 0, 10, 20, $fgColor, $this->font, $text) === false) {
                throw SPException::error(__u('Unable to create image'));
            }

            return $this->createPngImage($im);
        } catch (SPException $e) {
            processException($e);

            return false;
        }
    }
}
