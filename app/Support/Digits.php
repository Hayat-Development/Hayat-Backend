<?php

namespace App\Support;

final class Digits
{
    private const ARABIC = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];

    private const PERSIAN = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    private const WESTERN = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    public static function normalize(?string $value): string
    {
        return trim(str_replace(
            [...self::ARABIC, ...self::PERSIAN],
            [...self::WESTERN, ...self::WESTERN],
            (string) $value,
        ));
    }
}
