<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Teardown;

/** The person still owns a live tenant alone, so they cannot be detached yet (409 owner_of_live_tenant). */
final class OwnerOfLiveTenantException extends \RuntimeException
{
}
