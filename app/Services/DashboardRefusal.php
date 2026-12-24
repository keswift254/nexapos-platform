<?php

declare(strict_types=1);

namespace Platform\Services;

/** The owner dashboard said no: the words for the person, the HTTP status, and a short reason the page can act on. */
final class DashboardRefusal extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly string $reason = 'refused')
    {
        parent::__construct($message);
    }
}
