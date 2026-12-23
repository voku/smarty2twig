<?php

declare(strict_types=1);

namespace Demo;

final class User
{
    public function __construct(private string $name, public readonly array $roles = [])
    {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function can(string $what): bool
    {
        return in_array($what, $this->roles, true);
    }
}
