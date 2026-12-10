<?php

final class PriceType
{
    public const LABELS = [
        'prices' => 'Base price per unit',
        'variation' => 'Extra per unit',
        'one_off' => 'Extra per design',
    ];

    public static function isExtra(string $mode): bool
    {
        return in_array($mode, ['variation', 'one_off'], true);
    }

    public static function validAmount($value, string $mode): bool
    {
        return is_scalar($value) && isset(self::LABELS[$mode])
            && preg_match('/^-?\d+(?:\.\d{1,2})?$/D', (string)$value)
            && abs((float)$value) <= 999999.99
            && (self::isExtra($mode) || (float)$value >= 0);
    }
}
