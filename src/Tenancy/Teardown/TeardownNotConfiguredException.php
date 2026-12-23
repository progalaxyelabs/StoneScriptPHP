<?php

declare(strict_types=1);

namespace StoneScriptPHP\Tenancy\Teardown;

/** The gateway URL, platform or admin token needed to remove a tenant database is missing (503). */
final class TeardownNotConfiguredException extends \RuntimeException
{
}
