<?php

declare(strict_types=1);

namespace Platform\Services;

/** A sign-in step ShopSignin refuses, with the HTTP status and the words for the app. */
final class ShopSigninRefusal extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
