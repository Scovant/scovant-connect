<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Admin\DiscoverySwitch;
use Scovant\Connect\Admin\ReportRenderer;
use Scovant\Connect\Agents\AgentPolicy;
use Scovant\Connect\Agents\CustomerData;
use Scovant\Connect\Agents\Guard;
use Scovant\Connect\Agents\ReadOnlyMode;
use Scovant\Connect\Agents\RestGuard;
use Scovant\Connect\Tests\FakeHost;
use Scovant\Connect\Tests\WpStubs;

/** The part of WP_REST_Request the guard reads. */
final class FakeRestRequest
{
    /** @var mixed */
    private $params;

    /** @param mixed $params */
    public function __construct($params)
    {
        $this->params = $params;
    }

    /** @return mixed */
    public function get_url_params()
    {
        return $this->params;
    }
}

final class AgentReachTest extends TestCase
{
    private const ACTION = 'https://shop.example/wp-admin/admin-post.php';
    private const NONCE  = '<input type="hidden" name="_wpnonce" value="abc123" />';

    protected function setUp(): void
    {
        WpStubs::reset();
    }

    private static function shop(bool $readOnly, bool $noCustomerData, bool $appPassword = true): FakeHost
    {
        $host                          = AgentActionsTest::shop($readOnly);
        $host->usedApplicationPassword = $appPassword;
        if ($noCustomerData) {
            $host->options[CustomerData::OPTION] = '1';
        }
        return $host;
    }

    // ---- which ability a REST request runs ------------------------------

    public function testOnlyTheHandlerWordPressMatchedForRunningAnAbilityIsRecognised(): void
    {
        // WordPress has already matched the route, in any letter case or spelling it accepts;
        // the handler it picked and the name it read out of the address are what count.
        $run = array('callback' => array(new \WP_REST_Abilities_V1_Run_Controller(), 'execute_ability'));
        $this->assertSame('woocommerce/product-update', RestGuard::abilityFor($run, new FakeRestRequest(array('name' => 'woocommerce/product-update'))));
        $this->assertSame('WooCommerce/Product-Update', RestGuard::abilityFor($run, new FakeRestRequest(array('name' => 'WooCommerce/Product-Update'))), 'kept as given: the registry looks names up exactly');
        $this->assertSame('', RestGuard::abilityFor($run, new FakeRestRequest(array())), 'the run handler without a readable name');
        $this->assertSame('', RestGuard::abilityFor($run, new FakeRestRequest(array('name' => array('a/b')))));
        $this->assertSame('', RestGuard::abilityFor($run, null));

        foreach (array(
            array('callback' => array(new \stdClass(), 'execute_ability')),
            array('callback' => 'rest_get_server'),
            array('callback' => static function () { return null; }),
            array(),
            'not a handler',
            null,
        ) as $other) {
            $this->assertNull(RestGuard::abilityFor($other, new FakeRestRequest(array('name' => 'woocommerce/product-update'))));
        }
    }

    // ---- keeping orders and customer data from agents -------------------

    public function testTheCustomerDataSwitchRefusesTheKnownOrderAbilitiesAndNothingElse(): void
    {
        $on = self::shop(false, true);
        // The two order writes are on the list too: each returns the order it changed, customer details included.
        foreach (array('woocommerce/orders-query', 'woocommerce/order-notes-query', 'woocommerce/order-add-note', 'woocommerce/order-update-status') as $personal) {
            $viaCarrier = CustomerData::refusal($on, ReadOnlyMode::CARRIER, array('ability_name' => $personal, 'parameters' => array()));
            $this->assertIsString($viaCarrier, $personal);
            $this->assertStringContainsString($personal, $viaCarrier);
            $this->assertIsString(CustomerData::refusal($on, $personal, array()), 'exposed directly as a tool');
        }
        foreach (array('woocommerce/products-query', 'woocommerce/product-update', 'core/get-site-info', 'unknown/ability') as $other) {
            $this->assertNull(CustomerData::refusal($on, ReadOnlyMode::CARRIER, array('ability_name' => $other)), $other);
        }
        // Describing an ability is not reading orders; and a call that names nothing is not on the list.
        $this->assertNull(CustomerData::refusal($on, 'mcp-adapter/get-ability-info', array('ability_name' => 'woocommerce/orders-query')));
        $this->assertNull(CustomerData::refusal($on, null, array()));
        $this->assertNull(CustomerData::refusal($on, ReadOnlyMode::CARRIER, array()));
    }

    public function testOffItRefusesNothingAndReadsNoAbilityList(): void
    {
        $off = self::shop(false, false);
        $this->assertNull(CustomerData::refusal($off, 'woocommerce/orders-query', array()));
        $this->assertNull(AgentPolicy::refusal($off, 'woocommerce/orders-query', array()));
        $this->assertSame(0, $off->abilityDetailReads);
        foreach (array('0', '', 'yes', 1, true, null) as $value) {
            $host                                = self::shop(false, false);
            $host->options[CustomerData::OPTION] = $value;
            $this->assertFalse(CustomerData::isOn($host), json_encode($value));
        }
    }

    public function testTheTwoSwitchesAreIndependent(): void
    {
        $ordersOnly = self::shop(false, true);
        $this->assertNull(AgentPolicy::refusal($ordersOnly, ReadOnlyMode::CARRIER, array('ability_name' => 'woocommerce/product-update')), 'an agent may edit products');
        $this->assertIsString(AgentPolicy::refusal($ordersOnly, ReadOnlyMode::CARRIER, array('ability_name' => 'woocommerce/orders-query')));

        $readOnly = self::shop(true, false);
        $this->assertNull(AgentPolicy::refusal($readOnly, ReadOnlyMode::CARRIER, array('ability_name' => 'woocommerce/orders-query')), 'read-only mode alone still lets orders be read');
        $this->assertIsString(AgentPolicy::refusal($readOnly, ReadOnlyMode::CARRIER, array('ability_name' => 'woocommerce/product-update')));

        $both = self::shop(true, true);
        $this->assertIsString(AgentPolicy::refusal($both, ReadOnlyMode::CARRIER, array('ability_name' => 'woocommerce/orders-query')));
        $this->assertNull(AgentPolicy::refusal($both, ReadOnlyMode::CARRIER, array('ability_name' => 'woocommerce/products-query')));
    }

    public function testTheAdapterGuardAppliesBothRules(): void
    {
        $tool  = new FakeComponent(array('ability_name' => ReadOnlyMode::CARRIER));
        $error = Guard::decide(self::shop(false, true), array('ability_name' => 'woocommerce/orders-query', 'parameters' => array()), $tool);
        $this->assertInstanceOf(\WP_Error::class, $error);
        $this->assertSame('scovant_connect_agent_refused', $error->get_error_code());
        $args = array('ability_name' => 'woocommerce/products-query', 'parameters' => array());
        $this->assertSame($args, Guard::decide(self::shop(false, true), $args, $tool));
    }

    // ---- the abilities REST route ---------------------------------------

    public function testAnApplicationPasswordIsHeldToTheSameRulesOnTheAbilitiesRoute(): void
    {
        $on    = self::shop(true, false);
        $error = RestGuard::decide($on, null, 'woocommerce/product-update');
        $this->assertInstanceOf(\WP_Error::class, $error);
        $this->assertSame('scovant_connect_agent_refused', $error->get_error_code());
        $this->assertSame(array('status' => 403), $error->get_error_data());
        $this->assertStringContainsString('woocommerce/product-update', $error->get_error_message());

        $this->assertNull(RestGuard::decide($on, null, 'woocommerce/products-query'), 'a read goes on to WordPress');
        $this->assertInstanceOf(\WP_Error::class, RestGuard::decide($on, null, 'unknown/ability'), 'what cannot be read is refused, as through the adapter');
        $this->assertInstanceOf(\WP_Error::class, RestGuard::decide(self::shop(false, true), null, 'woocommerce/orders-query'));
        // The carrier has no special meaning here: it is not read-only, so it is refused.
        $this->assertInstanceOf(\WP_Error::class, RestGuard::decide($on, null, ReadOnlyMode::CARRIER));
        $this->assertInstanceOf(\WP_Error::class, RestGuard::decide(self::shop(false, true), null, ReadOnlyMode::CARRIER), 'the carrier with only the customer-data switch on');
        $this->assertInstanceOf(\WP_Error::class, RestGuard::decide($on, null, ''), 'the run handler without a name');
    }

    public function testASignedInBrowserSessionIsNotAffected(): void
    {
        $browser = self::shop(true, true, false);
        $this->assertNull(RestGuard::decide($browser, null, 'woocommerce/product-update'));
        $this->assertNull(RestGuard::decide($browser, null, 'woocommerce/orders-query'));
        $this->assertSame(0, $browser->abilityDetailReads);
    }

    public function testEveryOtherRouteAndAnEarlierAnswerAreLeftAlone(): void
    {
        $on = self::shop(true, true);
        $this->assertNull(RestGuard::decide($on, null, null), 'not the run handler');
        $this->assertSame(0, $on->appPasswordChecks, 'who is asking is looked at only for the one route');
        $earlier = new \WP_Error('other', 'no');
        $this->assertSame($earlier, RestGuard::decide($on, $earlier, 'woocommerce/products-query'));
        // WordPress ignores anything but an error here and runs the ability anyway: so must not we.
        foreach (array(array('already' => 'answered'), false, '', 0, array()) as $notAnError) {
            $this->assertInstanceOf(\WP_Error::class, RestGuard::decide($on, $notAnError, 'woocommerce/product-update'), json_encode($notAnError));
        }
    }

    public function testWithBothSwitchesOffTheRouteCostsNothing(): void
    {
        $off = self::shop(false, false);
        $this->assertNull(RestGuard::decide($off, null, 'woocommerce/product-update'));
        $this->assertSame(0, $off->appPasswordChecks);
        $this->assertSame(0, $off->abilityDetailReads);
    }

    public function testIfWeCannotTellHowTheRequestSignedInItIsTreatedAsAnAgent(): void
    {
        $host                 = self::shop(true, false);
        $host->failAppPassword = new \RuntimeException('not available');
        $this->assertInstanceOf(\WP_Error::class, RestGuard::decide($host, null, 'woocommerce/product-update'));
        $this->assertNull(RestGuard::decide($host, null, 'woocommerce/products-query'));
    }

    public function testTheRestGuardListensOnOneFilterAfterWordPressMatchedTheRoute(): void
    {
        RestGuard::register();
        $this->assertCount(1, WpStubs::$filters);
        $this->assertSame(array('rest_request_before_callbacks', Guard::PRIORITY, 3), array(WpStubs::$filters[0][0], WpStubs::$filters[0][2], WpStubs::$filters[0][3]));
    }

    public function testTheFilterReadsTheMatchedHandlerAndTheRequest(): void
    {
        $handler = array('callback' => array(new \WP_REST_Abilities_V1_Run_Controller(), 'execute_ability'));
        // No WordPress here: WordPressHost is not reachable, so only the path that needs no host is run.
        $this->assertNull(RestGuard::filter(null, array('callback' => 'x'), new FakeRestRequest(array('name' => 'woocommerce/product-update'))));
        $earlier = new \WP_Error('other', 'no');
        $this->assertSame($earlier, RestGuard::filter($earlier, $handler, new FakeRestRequest(array('name' => 'woocommerce/product-update'))));
    }

    // ---- the switch and the page ----------------------------------------

    public function testTheSwitchStoresItsOwnSetting(): void
    {
        DiscoverySwitch::apply(self::shop(false, false), array('switch' => 'agents_no_customer_data', 'publish' => '1'));
        $this->assertSame(array(array(CustomerData::OPTION, '1', false)), WpStubs::$writes);
        WpStubs::reset();
        DiscoverySwitch::apply(self::shop(false, true), array('switch' => 'agents_no_customer_data', 'publish' => '0'));
        $this->assertSame(array(array(CustomerData::OPTION, '0', false)), WpStubs::$writes);
    }

    public function testThePageOffersBothSwitchesAndKeepsItsClaimsBounded(): void
    {
        $html = ReportRenderer::agentsSection(self::shop(false, false), self::ACTION, self::NONCE);
        $this->assertStringContainsString('name="switch" value="agents_read_only"', $html);
        $this->assertStringContainsString('name="switch" value="agents_no_customer_data"', $html);
        $this->assertStringContainsString('data-customer-data="open"', $html);
        $this->assertStringContainsString('application password', $html);
        $this->assertStringContainsString('WooCommerce REST API', $html, 'what the modes still do not cover is named');
        $this->assertStringContainsString('known names', $html, 'the customer-data switch is a list, and says so');
        foreach (array('cannot change anything', 'cannot see customer data', 'fully read-only') as $overclaim) {
            $this->assertStringNotContainsString($overclaim, $html);
        }

        $on = ReportRenderer::agentsSection(self::shop(true, true), self::ACTION, self::NONCE);
        $this->assertStringContainsString('data-customer-data="kept"', $on);
        $this->assertSame(7, substr_count($on, 'data-refused="1"'), 'five changes and the two order reads');
        $kept = ReportRenderer::agentsSection(self::shop(false, true), self::ACTION, self::NONCE);
        $this->assertSame(4, substr_count($kept, 'data-refused="1"'), 'two order reads and two order writes');
        $this->assertStringContainsString('data-ability="woocommerce/order-add-note" data-group="changes" data-refused="1"', $kept);
        $this->assertStringContainsString('Other ways of signing in', $html, 'API keys and other sign-in plugins are named as not covered');
    }

    public function testEveryWayBackStillOffersBothSwitchesOff(): void
    {
        $fallback = ReportRenderer::agentsFallback(self::ACTION, self::NONCE);
        foreach (array('agents_read_only', 'agents_no_customer_data') as $switch) {
            $this->assertStringContainsString('name="switch" value="' . $switch . '"', $fallback);
        }
        $old               = self::shop(false, true);
        $old->abilitiesApi = false;
        $html              = ReportRenderer::agentsSection($old, self::ACTION, self::NONCE);
        $form              = substr($html, (int) strpos($html, 'value="agents_no_customer_data"'), 200);
        $this->assertStringContainsString('name="publish" value="0"', $form);
    }
}
