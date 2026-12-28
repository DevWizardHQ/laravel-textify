<?php

declare(strict_types=1);

namespace DevWizard\Textify\Support;

final class Flag
{
    public static function on(string $key): bool
    {
        $value = config($key);

        return $value === null || $value === '' || (is_float($value) && is_nan($value)) || (filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true);
    }
}
