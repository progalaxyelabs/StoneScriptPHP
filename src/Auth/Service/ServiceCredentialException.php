<?php

declare(strict_types=1);

namespace StoneScriptPHP\Auth\Service;

/**
 * The service credential cannot be used. Never carries a key, token or header. `$retryable` is true when auth could not
 * be reached or answered 5xx: the caller answers with a retryable error and creates nothing half-way.
 *
 * @since 19.0.0
 */
final class ServiceCredentialException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}
