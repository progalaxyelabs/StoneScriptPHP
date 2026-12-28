<?php

declare(strict_types=1);

namespace StoneScriptPHP\Subscriptions;

use StoneScriptPHP\Database;

/**
 * Small shared helpers for the Subscriptions module's main-database calls.
 *
 * @internal
 * @package StoneScriptPHP\Subscriptions
 */
final class SubscriptionDb
{
    /**
     * Run $fn against the platform's main database and return its result. In
     * gateway mode the gateway client's tenant routing is cleared for the call
     * and restored afterwards; other DB modes talk to one database already.
     *
     * @template T
     * @param \Closure(): T $fn
     * @return T
     */
    public static function onMain(\Closure $fn): mixed
    {
        if (!Database::isGatewayMode()) {
            return $fn();
        }

        $gw = Database::getGatewayClient();
        $prev = $gw->getTenantId();
        $gw->setTenantId(null);
        try {
            return $fn();
        } finally {
            $gw->setTenantId($prev);
        }
    }

    /**
     * Call a `RETURNS JSON` function and decode its single value, whether the
     * transport returns it wrapped as [{fn_name: json}] or as a row.
     */
    public static function callJson(string $fnName, array $params): ?array
    {
        $rows = Database::fn($fnName, $params, \StoneScriptPHP\Auth\Actor::platform());
        $row = $rows[0] ?? null;
        if (is_object($row)) {
            $row = (array) $row;
        }
        if (!is_array($row)) {
            return null;
        }
        if (array_key_exists($fnName, $row)) {
            $value = $row[$fnName];
            if (is_string($value)) {
                $value = json_decode($value, true);
            }
            return is_array($value) ? $value : null;
        }
        return $row === [] ? null : $row;
    }
}
