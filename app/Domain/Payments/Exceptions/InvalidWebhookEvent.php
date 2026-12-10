<?php

namespace App\Domain\Payments\Exceptions;

use RuntimeException;

/**
 * A webhook request that is not a verified Stripe event: bad or missing signature, unparsable
 * payload, or no secret configured for the endpoint. The webhook controller answers it with 400.
 */
class InvalidWebhookEvent extends RuntimeException {}
