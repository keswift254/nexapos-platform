<?php

declare(strict_types=1);

namespace Platform\Services;

/** A sign-in step ShopSignin refuses, with the HTTP status and the words for the app. */
final class ShopSigninRefusal extends \RuntimeException
{
    /** [$reason]: a word the app acts on ('authenticator_required', 'update_required'), or '' when there is none. */
    public function __construct(string $message, public readonly int $status, public readonly string $reason = '')
    {
        parent::__construct($message);
    }
}
