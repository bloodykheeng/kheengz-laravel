<?php

namespace App\Payments;

use RuntimeException;
use Throwable;

/**
 * A gateway refused a prompt or could not be reached. The message is written for the person paying; the context
 * (status, body) is for the log and the payment row.
 */
class PaymentGatewayException extends RuntimeException
{
    /** @param  array<string, mixed>  $context */
    public function __construct(string $message, public readonly array $context = [], ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
