<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Admin\DiscoverySwitch;
use Scovant\Connect\Admin\ReportRenderer;
use Scovant\Connect\Agents\Guard;
use Scovant\Connect\Agents\ReadOnlyMode;
use Scovant\Connect\Diagnostics\AgentActionsCheck;
use Scovant\Connect\Diagnostics\Finding;
use Scovant\Connect\Diagnostics\Runner;
use Scovant\Connect\Tests\FakeHost;
use Scovant\Connect\Tests\WpStubs;

/** A stand-in for the adapter's tool object: it says which ability is behind it the way the adapter's does. */
final class FakeComponent
{
    /** @var mixed */
    private $context;

    /** @param mixed $context */
    public function __construct($context)
    {
        $this->context = $context;
    }

    /** @return mixed */
    public function get_observability_context()
    {
        return $this->context;
    }
}

final class AgentsGlueTest extends TestCase
{
    private const ACTION = 'https://shop.example/wp-admin/admin-post.php';
    private const NONCE  = '<input type="hidden" name="_wpnonce" value="abc123" />';

    protected function setUp(): void
    {
        WpStubs::reset();
    }

    private static function tool(string $ability): FakeComponent
    {
        return new FakeComponent(array('component_type' => 'tool', 'ability_name' => $ability, 'source' => 'ability'));
    }

    // ---- the switch -----------------------------------------------------

    public function testTheThirdSwitchStoresItsOwnSettingAndNothingElse(): void
    {
        DiscoverySwitch::apply(AgentActionsTest::shop(), array('switch' => 'agents_read_only', 'publish' => '1'));
        $this->assertSame(array(array(ReadOnlyMode::OPTION, '1', false)), WpStubs::$writes);

        WpStubs::reset();
        DiscoverySwitch::apply(AgentActionsTest::shop(true), array('switch' => 'agents_read_only', 'publish' => '0'));
        $this->assertSame(array(array(ReadOnlyMode::OPTION, '0', false)), WpStubs::$writes);
    }

    public function testItCanBeSwitchedOnBeforeAnAdapterIsInstalled(): void
    {
        $bare = new FakeHost();
        DiscoverySwitch::apply($bare, array('switch' => 'agents_read_only', 'publish' => '1'));
        $this->assertSame(array(array(ReadOnlyMode::OPTION, '1', false)), WpStubs::$writes);
    }

    public function testTheSameChecksGuardIt(): void
    {
        WpStubs::$can = false;
        try {
            DiscoverySwitch::apply(AgentActionsTest::shop(), array('switch' => 'agents_read_only', 'publish' => '1'));
            $this->fail('the request was not refused');
        } catch (\RuntimeException $refused) {
            $this->assertSame('wp_die 403', $refused->getMessage());
        }
        WpStubs::$can     = true;
        WpStubs::$nonceOk = false;
        try {
            DiscoverySwitch::apply(AgentActionsTest::shop(), array('switch' => 'agents_read_only', 'publish' => '1'));
            $this->fail('the request was not refused');
        } catch (\RuntimeException $refused) {
            $this->assertSame('wp_die 403', $refused->getMessage());
        }
        $this->assertSame(array(), WpStubs::$writes);
    }

    // ---- the guard ------------------------------------------------------

    public function testTheGuardListensOnEveryWayTheAdapterRunsAnAbility(): void
    {
        Guard::register();
        $hooks = array();
        foreach (WpStubs::$filters as $filter) {
            $hooks[$filter[0]] = array($filter[2], $filter[3]);
            $this->assertIsCallable($filter[1]);
        }
        $this->assertSame(
            array(
                'mcp_adapter_pre_tool_call'     => array(Guard::PRIORITY, 4),
                'mcp_adapter_pre_prompt_get'    => array(Guard::PRIORITY, 4),
                'mcp_adapter_pre_resource_read' => array(Guard::PRIORITY, 4),
            ),
            $hooks
        );
        $this->assertGreaterThanOrEqual(1000, Guard::PRIORITY, 'after other plugins have had their say');
    }

    public function testOffTheArgumentsPassThroughUntouched(): void
    {
        $args = array('ability_name' => 'woocommerce/product-delete', 'parameters' => array('id' => 7));
        $this->assertSame($args, Guard::decide(AgentActionsTest::shop(), $args, self::tool(ReadOnlyMode::CARRIER)));
        $this->assertSame($args, Guard::decide(AgentActionsTest::shop(), $args, null));
    }

    public function testOnAChangeBecomesAnErrorAndAReadPassesUntouched(): void
    {
        $on     = AgentActionsTest::shop(true);
        $delete = array('ability_name' => 'woocommerce/product-delete', 'parameters' => array('id' => 7));
        $error  = Guard::decide($on, $delete, self::tool(ReadOnlyMode::CARRIER));
        $this->assertInstanceOf(\WP_Error::class, $error);
        $this->assertSame('scovant_connect_agent_refused', $error->get_error_code());
        $this->assertStringContainsString('woocommerce/product-delete', $error->get_error_message());

        $query = array('ability_name' => 'woocommerce/products-query', 'parameters' => array('search' => 'mug'));
        $this->assertSame($query, Guard::decide($on, $query, self::tool(ReadOnlyMode::CARRIER)));
        $this->assertSame(array('search' => 'mug'), Guard::decide($on, array('search' => 'mug'), self::tool('woocommerce/products-query')));
        $this->assertInstanceOf(\WP_Error::class, Guard::decide($on, array('id' => 7), self::tool('woocommerce/product-delete')));
    }

    public function testAnEarlierRefusalIsKept(): void
    {
        $earlier = new \WP_Error('other_plugin', 'no');
        $this->assertSame($earlier, Guard::decide(AgentActionsTest::shop(true), $earlier, self::tool('woocommerce/products-query')));
        $this->assertSame($earlier, Guard::decide(AgentActionsTest::shop(), $earlier, self::tool('woocommerce/products-query')));
    }

    public function testAToolThatDoesNotSayWhichAbilityItRunsIsRefusedWhileOn(): void
    {
        $on   = AgentActionsTest::shop(true);
        $junk = array(null, 'tool', new \stdClass(), new FakeComponent(null), new FakeComponent('x'), new FakeComponent(array()), new FakeComponent(array('ability_name' => 7)), new FakeComponent(array('ability_name' => '')));
        foreach ($junk as $component) {
            $this->assertInstanceOf(\WP_Error::class, Guard::decide($on, array('ability_name' => 'woocommerce/products-query'), $component));
            $this->assertSame(array(), Guard::decide(AgentActionsTest::shop(), array(), $component));
        }
    }

    // ---- the finding ----------------------------------------------------

    private function finding(FakeHost $host): Finding
    {
        $found = (new AgentActionsCheck())->run($host);
        $this->assertCount(1, $found);
        $this->assertSame('agent_actions', $found[0]->id);
        return $found[0];
    }

    public function testTheFindingCountsWhatIsOpenAndSaysWhenTheModeIsOn(): void
    {
        $off = $this->finding(AgentActionsTest::shop());
        $this->assertSame(Finding::INFO, $off->status);
        $this->assertStringStartsWith('9 abilities are open', $off->detail);
        $this->assertStringContainsString('; 5 of them can change or delete data', $off->detail);

        $on = $this->finding(AgentActionsTest::shop(true));
        $this->assertSame(Finding::OK, $on->status);
        $this->assertStringContainsString('Read-only mode', $on->detail);
        $this->assertStringContainsString('9 abilities are open', $on->detail);
        $this->assertStringContainsString('calls to the 5 that', $on->detail);

        $none          = AgentActionsTest::shop();
        $none->plugins = array();
        $none->routes  = array();
        $this->assertSame(Finding::INFO, $this->finding($none)->status);
        $this->assertStringContainsString('MCP Adapter', $this->finding($none)->detail);

        $old               = AgentActionsTest::shop();
        $old->abilitiesApi = false;
        $this->assertSame(Finding::INFO, $this->finding($old)->status);
    }

    public function testASiteWhoseExposedAbilitiesOnlyReadIsOk(): void
    {
        $host                 = AgentActionsTest::shop();
        $host->abilityDetails = array_slice($host->abilityDetails, 0, 1);
        $this->assertSame(Finding::OK, $this->finding($host)->status);
    }

    public function testModeOnWithoutAnAdapterDoesNotClaimProtection(): void
    {
        $none          = AgentActionsTest::shop(true);
        $none->plugins = array();
        $none->routes  = array();
        $this->assertSame(Finding::INFO, $this->finding($none)->status);
    }

    public function testTheStandardRunIncludesItAndAFailureIsNotAFinding(): void
    {
        $host                = AgentActionsTest::shop();
        $host->failAbilities = new \RuntimeException('registry not ready');
        $byId                = array();
        foreach (Runner::standard()->run($host) as $finding) {
            $byId[$finding->id] = $finding->status;
        }
        $this->assertSame(Finding::NOT_CHECKED, $byId['agent_actions']);
    }

    // ---- the section ----------------------------------------------------

    private function section(FakeHost $host): string
    {
        return ReportRenderer::agentsSection($host, self::ACTION, self::NONCE);
    }

    public function testOffListsEveryExposedAbilityWithItsGroupAndOffersTheSwitch(): void
    {
        $html = $this->section(AgentActionsTest::shop());
        $this->assertStringContainsString('data-agents-state="off"', $html);
        $this->assertSame(9, substr_count($html, 'data-ability="'));
        $this->assertStringContainsString('data-ability="woocommerce/product-delete" data-group="deletes"', $html);
        $this->assertStringContainsString('data-ability="woocommerce/orders-query" data-group="reads_personal"', $html);
        $this->assertStringNotContainsString('data-ability="mcp-adapter/execute-ability"', $html);
        $this->assertStringContainsString('name="switch" value="agents_read_only"', $html);
        $this->assertStringContainsString('name="publish" value="1"', $html);
        $this->assertStringContainsString(self::NONCE, $html);
        $this->assertStringContainsString('declares', $html, 'the grouping is the author\'s claim, and the page says so');
    }

    public function testOnOffersOnlySwitchingOff(): void
    {
        $html = $this->section(AgentActionsTest::shop(true));
        $this->assertStringContainsString('data-agents-state="on"', $html);
        $readOnlyForm = substr($html, strpos($html, 'value="agents_read_only"'), 200);
        $this->assertStringContainsString('name="publish" value="0"', $readOnlyForm);
        $this->assertStringNotContainsString('name="publish" value="1"', $readOnlyForm);
        $this->assertSame(1, substr_count($html, 'value="agents_read_only"'));
        $this->assertSame(5, substr_count($html, 'data-refused="1"'));
    }

    public function testNamesAndLabelsFromTheSiteAreEscaped(): void
    {
        $host                 = AgentActionsTest::shop();
        $host->abilityDetails = array(array('name' => 'evil/"><script>alert(1)</script>', 'label' => '<img src=x onerror=alert(1)>', 'meta' => array('public' => true)));
        $html                 = $this->section($host);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('data-group="undeclared"', $html);
    }

    public function testWithoutAnAdapterItSaysSoAndStillOffersTheSwitch(): void
    {
        $none          = AgentActionsTest::shop();
        $none->plugins = array();
        $none->routes  = array();
        $html          = $this->section($none);
        $this->assertStringContainsString('data-agents-state="no_adapter"', $html);
        $this->assertSame(0, substr_count($html, 'data-ability="'));
        $this->assertStringContainsString('name="switch" value="agents_read_only"', $html);
    }

    public function testWithoutTheAbilitiesApiThereIsNothingToSwitchOnButOnCanBeTakenBack(): void
    {
        $old               = AgentActionsTest::shop();
        $old->abilitiesApi = false;
        $html              = $this->section($old);
        $this->assertStringContainsString('data-agents-state="no_api"', $html);
        $this->assertStringNotContainsString('<form', $html);

        $stillOn               = AgentActionsTest::shop(true);
        $stillOn->abilitiesApi = false;
        $html                  = $this->section($stillOn);
        $this->assertStringContainsString('name="publish" value="0"', $html);
    }

    public function testWithoutAVisibleAdapterThePageDoesNotClaimThereIsNone(): void
    {
        $none          = AgentActionsTest::shop();
        $none->plugins = array();
        $none->routes  = array();
        $this->assertStringContainsString('cannot see', $this->section($none));
        $this->assertStringContainsString('cannot see', $this->finding($none)->detail);
    }

    public function testThePageSaysWhatTheModeDoesNotCover(): void
    {
        $html = $this->section(AgentActionsTest::shop());
        $this->assertStringContainsString('not the password', $html, 'the same credential still works over REST');
        $this->assertStringContainsString('Abilities REST', $html);
        $this->assertStringContainsString('resources and prompts', $html);
        $this->assertStringContainsString('own three tools', $html);
    }

    public function testIfTheSectionCannotBeBuiltTheModeCanStillBeSwitchedOff(): void
    {
        $html = ReportRenderer::agentsFallback(self::ACTION, self::NONCE);
        $this->assertStringContainsString('name="switch" value="agents_read_only"', $html);
        $this->assertStringContainsString('name="publish" value="0"', $html);
        $this->assertStringNotContainsString('name="publish" value="1"', $html);
        $this->assertStringContainsString(self::NONCE, $html);
    }

    public function testAnEmptyListSaysNothingIsOpen(): void
    {
        $host                 = AgentActionsTest::shop();
        $host->abilityDetails = array();
        $html                 = $this->section($host);
        $this->assertStringContainsString('data-agents-state="off"', $html);
        $this->assertStringNotContainsString('<table', $html);
    }
}
