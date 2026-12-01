<?php

declare(strict_types=1);

namespace Catch\Support;

use InvalidArgumentException;

final class TagName
{
    public static function normalize(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    }

    public static function isValid(string $name): bool
    {
        return mb_strlen(str_replace(' ', '', $name)) >= 2 && mb_strlen($name) <= 100;
    }

    public static function validate(string $name): string
    {
        $name = self::normalize($name);
        if (!self::isValid($name)) {
            throw new InvalidArgumentException('Enter a tag name with at least two non-whitespace characters and at most 100 characters.');
        }
        return $name;
    }
}
