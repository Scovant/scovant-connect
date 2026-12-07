<?php
/**
 * Holds an application password to the agent switches on WordPress's own
 * REST route for running abilities. An agent signs in with an application
 * password; without this, the same password could run through this route
 * what the MCP Adapter refuses.
 *
 * The decision is made after WordPress has matched the request to a route,
 * from the handler it picked and the ability name it read out of the address.
 * Re-reading the address here would differ from WordPress's own matching
 * (letter case, a trailing line break) and could be spelled around.
 *
 * Only that one handler, and only requests that signed in with an application
 * password. A signed-in browser session and every other REST route are left
 * exactly as they are.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Agents;

use Scovant\Connect\Diagnostics\Host;
use Scovant\Connect\Diagnostics\WordPressHost;

final class RestGuard
{
    public static function register(): void
    {
        add_filter('rest_request_before_callbacks', array(self::class, 'filter'), Guard::PRIORITY, 3);
    }

    /**
     * @param mixed $response An error found before the callbacks, or anything else (which WordPress ignores here).
     * @param mixed $handler  The route handler WordPress matched.
     * @param mixed $request  The request.
     * @return mixed $response unchanged, or a WP_Error that stops the request before the ability runs.
     */
    public static function filter($response, $handler = null, $request = null)
    {
        $ability = self::abilityFor($handler, $request);
        if (null === $ability) {
            return $response;
        }
        return self::decide(new WordPressHost(), $response, $ability);
    }

    /**
     * The ability this request would run: null when the handler is not WordPress's
     * abilities run route, an empty string when it is but no name can be read.
     *
     * @param mixed $handler
     * @param mixed $request
     */
    public static function abilityFor($handler, $request): ?string
    {
        $callback = is_array($handler) && isset($handler['callback']) ? $handler['callback'] : null;
        if (!is_array($callback) || !isset($callback[0]) || !$callback[0] instanceof \WP_REST_Abilities_V1_Run_Controller) {
            return null;
        }
        $params = is_object($request) && method_exists($request, 'get_url_params') ? $request->get_url_params() : null;
        $name   = is_array($params) && isset($params['name']) && is_string($params['name']) ? $params['name'] : '';
        return $name;
    }

    /**
     * @param mixed       $response
     * @param string|null $ability  The ability the request would run; null when it is not the run route.
     * @return mixed
     */
    public static function decide(Host $host, $response, ?string $ability)
    {
        // An error already stops the request; WordPress ignores anything else here and would run the ability.
        if (is_wp_error($response) || null === $ability || !AgentPolicy::anyOn($host)) {
            return $response;
        }
        try {
            $agent = $host->requestUsedApplicationPassword();
        } catch (\Throwable $error) {
            // Not knowing how the request signed in is not a reason to let it through.
            $agent = true;
        }
        if (!$agent) {
            return $response;
        }
        if ('' === $ability) {
            $refusal = __('This site restricts what agents may run, and this request does not say which ability it runs.', 'scovant-connect');
        } else {
            // The adapter's carrier tool has no business on this route; without arguments it names nothing.
            $refusal = AgentPolicy::refusal($host, $ability, array());
            if (null === $refusal && ReadOnlyMode::CARRIER === $ability) {
                $refusal = __('This site restricts what agents may run, and this tool is only available through the MCP Adapter.', 'scovant-connect');
            }
        }
        return null === $refusal ? $response : new \WP_Error(AgentPolicy::ERROR_CODE, $refusal, array('status' => 403));
    }
}
