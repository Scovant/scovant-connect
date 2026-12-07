<?php
/**
 * The second agent switch: keep orders and customer data from agents. While
 * on, a call to an ability known to return order or customer data is refused.
 *
 * It is a list of known names. An ability that returns customer data and is
 * not on the list is not caught.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Agents;

use Scovant\Connect\Diagnostics\Host;

final class CustomerData
{
    public const OPTION = 'scovant_connect_agents_no_customer_data';

    /**
     * Abilities known to return order or customer data. Fixed: nothing is guessed
     * from a name. The two order writes are here because each returns the order
     * it changed, customer details included (WooCommerce 11.3.1).
     */
    public const NAMES = array('woocommerce/orders-query', 'woocommerce/order-notes-query', 'woocommerce/order-add-note', 'woocommerce/order-update-status');

    public static function isOn(Host $host): bool
    {
        return '1' === $host->option(self::OPTION, '0');
    }

    /**
     * Why this call is refused, or null when this switch has nothing against it.
     *
     * @param string|null $ability The ability behind the call; null when there is none.
     * @param mixed       $args    The call's arguments.
     */
    public static function refusal(Host $host, ?string $ability, $args): ?string
    {
        if (!self::isOn($host)) {
            return null;
        }
        $target = $ability;
        if (ReadOnlyMode::CARRIER === $ability) {
            $target = is_array($args) && isset($args['ability_name']) && is_string($args['ability_name']) ? $args['ability_name'] : null;
        }
        if (null === $target || !in_array($target, self::NAMES, true)) {
            return null;
        }
        /* translators: %s: name of an ability, e.g. woocommerce/orders-query. */
        return sprintf(__('This site keeps orders and customer data from agents, so "%s" was not run.', 'scovant-connect'), $target);
    }
}
