<?php

declare(strict_types=1);

namespace StoneScriptPHP\Subscriptions\Dto;

/**
 * Response contract for POST {prefix}/order: what the frontend needs to open
 * the payment gateway's hosted checkout for a subscription order.
 *
 * @package StoneScriptPHP\Subscriptions\Dto
 */
class SubscriptionOrderDto
{
    public string $order_id = '';
    public string $plan_code = '';
    public int $amount_cents = 0;
    public string $currency = '';
    public string $key_id = '';
}
