<?php

declare(strict_types=1);

namespace Demo;

final class Status
{
    public const OPEN = 'open';

    public static function label(string $status): string
    {
        return ucfirst($status) . '!';
    }
}
