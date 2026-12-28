<?php

declare(strict_types=1);

namespace DevWizard\Textify\Support;

final class Flag
{
    /** A (bool) cast that takes NAN, which PHP 8.5 warns about, as the default. */
    public static function cast(mixed $value, bool $default): bool
    {
        return is_float($value) && is_nan($value) ? $default : (bool) $value;
    }

    public static function on(string $key): bool
    {
        $value = config($key);

        return $value === null || $value === '' || (is_float($value) && is_nan($value)) || (filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true);
    }
}
