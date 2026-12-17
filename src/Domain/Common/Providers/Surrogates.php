<?php

declare(strict_types=1);
/*
 * sysPass
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

namespace SP\Domain\Common\Providers;

/**
 * The text that the browser's encryption library sends
 *
 * JSEncrypt writes the characters outside of the basic plane, as an emoji, in two halves of three
 * bytes each instead of in four bytes. It is not valid UTF-8: the API could not answer with it, and
 * what was copied was not what had been typed.
 */
final class Surrogates
{
    private const PAIR = '/\xED([\xA0-\xAF])([\x80-\xBF])\xED([\xB0-\xBF])([\x80-\xBF])/';

    /**
     * Join the halves of each character. Valid UTF-8 has none, and goes as it is.
     */
    public static function join(string $text): string
    {
        return (string)preg_replace_callback(
            self::PAIR,
            static function (array $bytes): string {
                $high = (ord($bytes[1]) & 0x0F) << 6 | (ord($bytes[2]) & 0x3F);
                $low = (ord($bytes[3]) & 0x0F) << 6 | (ord($bytes[4]) & 0x3F);

                return mb_chr(0x10000 + ($high << 10 | $low), 'UTF-8');
            },
            $text
        );
    }
}
