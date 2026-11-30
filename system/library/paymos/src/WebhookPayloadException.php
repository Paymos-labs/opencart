<?php

declare(strict_types=1);

namespace PaymosOpenCart;

/**
 * Deterministic webhook payload, snapshot, or domain-scope validation error.
 * Mapped to HTTP 400 by CallbackProcessor so transient DB/lock/transport
 * failures (mapped to 409/500/503) are never confused with bad requests.
 */
final class WebhookPayloadException extends \RuntimeException
{
}
