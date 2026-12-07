<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Agents\AgentActions;
use Scovant\Connect\Agents\ReadOnlyMode;
use Scovant\Connect\Diagnostics\McpAdapterCheck;
use Scovant\Connect\Tests\FakeHost;

final class AgentActionsTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function meta(?array $annotations, $mcpPublic = true): array
    {
        $meta = array('show_in_rest' => true, 'mcp' => array('public' => $mcpPublic, 'type' => 'tool'), 'public' => false);
        if (null !== $annotations) {
            $meta['annotations'] = $annotations;
        }
        return $meta;
    }

    /** The eight abilities WooCommerce 11.3.1 registers, as measured, plus the adapter's own. */
    public static function shop(bool $on = false): FakeHost
    {
        $read    = array('readonly' => true, 'destructive' => false, 'idempotent' => true);
        $change  = array('readonly' => false, 'destructive' => false, 'idempotent' => false);
        $destroy = array('readonly' => false, 'destructive' => true, 'idempotent' => false);
        $host    = new FakeHost();
        $host->plugins        = array(McpAdapterCheck::ADAPTER => '0.7.2', 'woocommerce/woocommerce.php' => '11.3.1');
        $host->routes         = array('/mcp/mcp-adapter-default-server');
        $host->abilityDetails = array(
            array('name' => 'core/get-site-info', 'label' => 'Get Site Information', 'meta' => array('annotations' => $read, 'public' => true, 'show_in_rest' => true)),
            array('name' => 'mcp-adapter/discover-abilities', 'label' => 'Discover Abilities', 'meta' => array('annotations' => $read, 'public' => false)),
            array('name' => 'mcp-adapter/get-ability-info', 'label' => 'Get Ability Info', 'meta' => array('annotations' => $read, 'public' => false)),
            array('name' => 'mcp-adapter/execute-ability', 'label' => 'Execute Ability', 'meta' => array('annotations' => $destroy, 'public' => false)),
            array('name' => 'woocommerce/orders-query', 'label' => 'Query orders', 'meta' => self::meta($read)),
            array('name' => 'woocommerce/order-add-note', 'label' => 'Add order note', 'meta' => self::meta($change)),
            array('name' => 'woocommerce/order-notes-query', 'label' => 'Query order notes', 'meta' => self::meta($read)),
            array('name' => 'woocommerce/order-update-status', 'label' => 'Update order status', 'meta' => self::meta($destroy)),
            array('name' => 'woocommerce/products-query', 'label' => 'Query products', 'meta' => self::meta($read)),
            array('name' => 'woocommerce/product-create', 'label' => 'Create product', 'meta' => self::meta($change)),
            array('name' => 'woocommerce/product-delete', 'label' => 'Delete product', 'meta' => self::meta(array('readonly' => false, 'destructive' => true, 'idempotent' => true))),
            array('name' => 'woocommerce/product-update', 'label' => 'Update product', 'meta' => self::meta($destroy)),
        );
        if ($on) {
            $host->options[ReadOnlyMode::OPTION] = '1';
        }
        return $host;
    }

    public function testTheStockShopIsGroupedByWhatEachAbilityDeclares(): void
    {
        $groups = array();
        foreach (AgentActions::rows(self::shop()) as $row) {
            $groups[$row['name']] = $row['group'];
        }
        $this->assertSame(
            array(
                'core/get-site-info'              => AgentActions::READS,
                'woocommerce/products-query'      => AgentActions::READS,
                'woocommerce/order-notes-query'   => AgentActions::READS_PERSONAL,
                'woocommerce/orders-query'        => AgentActions::READS_PERSONAL,
                'woocommerce/order-add-note'      => AgentActions::CHANGES,
                'woocommerce/product-create'      => AgentActions::CHANGES,
                'woocommerce/order-update-status' => AgentActions::DELETES,
                'woocommerce/product-delete'      => AgentActions::DELETES,
                'woocommerce/product-update'      => AgentActions::DELETES,
            ),
            $groups,
            'only abilities the adapter exposes, reads first, then by name'
        );
        $this->assertSame(array('total' => 9, 'changing' => 5), AgentActions::counts(AgentActions::rows(self::shop())));
    }

    /** @return array<string,array{0:mixed,1:string}> */
    public static function declarations(): array
    {
        return array(
            'read'                         => array(array('readonly' => true, 'destructive' => false), AgentActions::READS),
            'read, destructive not stated' => array(array('readonly' => true), AgentActions::READS),
            'change'                       => array(array('readonly' => false, 'destructive' => false), AgentActions::CHANGES),
            'change, destructive missing'  => array(array('readonly' => false), AgentActions::CHANGES),
            'destructive'                  => array(array('readonly' => false, 'destructive' => true), AgentActions::DELETES),
            'read-only AND destructive'    => array(array('readonly' => true, 'destructive' => true), AgentActions::DELETES),
            'destructive only'             => array(array('destructive' => true), AgentActions::DELETES),
            // WordPress fills in what the author left out with null: this is the shape a real site holds.
            'read, rest filled with null'  => array(array('readonly' => true, 'destructive' => null, 'idempotent' => null), AgentActions::READS),
            'change, rest filled in'       => array(array('readonly' => false, 'destructive' => null, 'idempotent' => null), AgentActions::CHANGES),
            'all filled with null'         => array(array('readonly' => null, 'destructive' => null, 'idempotent' => null), AgentActions::UNDECLARED),
            'destructive, readonly null'   => array(array('readonly' => null, 'destructive' => true), AgentActions::DELETES),
            'nothing declared'             => array(null, AgentActions::UNDECLARED),
            'empty'                        => array(array(), AgentActions::UNDECLARED),
            'readonly as a string'         => array(array('readonly' => 'true'), AgentActions::UNDECLARED),
            'readonly as 1'                => array(array('readonly' => 1), AgentActions::UNDECLARED),
            'readonly null'                => array(array('readonly' => null, 'destructive' => false), AgentActions::UNDECLARED),
            'destructive as a string'      => array(array('readonly' => true, 'destructive' => 'no'), AgentActions::UNDECLARED),
            'annotations not a list'       => array('readonly', AgentActions::UNDECLARED),
        );
    }

    /**
     * @dataProvider declarations
     * @param mixed $annotations
     */
    public function testAnAbilityIsAReadOnlyWhenItSaysExactlyThat($annotations, string $group): void
    {
        $meta = array('annotations' => $annotations);
        $this->assertSame($group, AgentActions::group('x/y', $meta));
        $this->assertSame(AgentActions::READS === $group, AgentActions::declaredReadOnly($meta));
    }

    public function testMetadataThatIsNotAListIsUndeclared(): void
    {
        foreach (array(null, 'x', 7, new \stdClass()) as $junk) {
            $this->assertSame(AgentActions::UNDECLARED, AgentActions::group('x/y', $junk));
            $this->assertFalse(AgentActions::declaredReadOnly($junk));
            $this->assertFalse(AgentActions::exposed($junk));
        }
    }

    public function testExposureFollowsTheAdaptersOwnRule(): void
    {
        $this->assertTrue(AgentActions::exposed(array('mcp' => array('public' => true))));
        $this->assertFalse(AgentActions::exposed(array('mcp' => array('public' => false), 'public' => true)), 'an explicit mcp flag wins');
        $this->assertTrue(AgentActions::exposed(array('public' => true)), 'inherited from the general flag');
        $this->assertTrue(AgentActions::exposed(array('mcp' => array('public' => null), 'public' => true)));
        $this->assertFalse(AgentActions::exposed(array('public' => 1)), 'only a real true is inherited');
        $this->assertFalse(AgentActions::exposed(array()));
        $this->assertFalse(AgentActions::exposed(array('mcp' => 'yes', 'public' => true)), 'malformed mcp metadata is not exposed');
        $this->assertTrue(AgentActions::exposed(array('mcp' => array('public' => 1))), 'the adapter casts an explicit flag');
    }

    public function testStateSaysWhyThereIsNoList(): void
    {
        $this->assertSame(AgentActions::STATE_LIST, AgentActions::state(self::shop()));
        $none          = self::shop();
        $none->plugins = array();
        $none->routes  = array();
        $this->assertSame(AgentActions::STATE_NO_ADAPTER, AgentActions::state($none));
        $old               = self::shop();
        $old->abilitiesApi = false;
        $this->assertSame(AgentActions::STATE_NO_API, AgentActions::state($old));

        // An adapter another plugin bundles has no plugin entry of its own, but its server is there.
        $bundled          = self::shop();
        $bundled->plugins = array('some-plugin/some-plugin.php' => '1.0');
        $this->assertSame(AgentActions::STATE_LIST, AgentActions::state($bundled));
        $bundled->routes = array('/mcp', '/mcp/', '/wp/v2/posts', '/mcpx/server');
        $this->assertSame(AgentActions::STATE_NO_ADAPTER, AgentActions::state($bundled), 'a namespace index or a look-alike is not a server');
    }

    public function testMalformedAbilityEntriesAreSkippedNotFatal(): void
    {
        $host                 = self::shop();
        $host->abilityDetails = array('junk', array('label' => 'no name'), array('name' => '', 'meta' => array('public' => true)), array('name' => 'a/b', 'meta' => array('public' => true)));
        $rows                 = AgentActions::rows($host);
        $this->assertCount(1, $rows);
        $this->assertSame(array('name' => 'a/b', 'label' => 'a/b', 'group' => AgentActions::UNDECLARED), $rows[0]);
    }

    // ---- read-only mode -------------------------------------------------

    public function testOffRefusesNothing(): void
    {
        $this->assertNull(ReadOnlyMode::refusal(self::shop(), ReadOnlyMode::CARRIER, array('ability_name' => 'woocommerce/product-delete')));
        $this->assertNull(ReadOnlyMode::refusal(self::shop(), null, array()));
    }

    public function testOnLetsReadsThroughTheCarrierAndRefusesEveryChange(): void
    {
        $on = self::shop(true);
        foreach (array('woocommerce/products-query', 'woocommerce/orders-query', 'woocommerce/order-notes-query', 'core/get-site-info') as $read) {
            $this->assertNull(ReadOnlyMode::refusal($on, ReadOnlyMode::CARRIER, array('ability_name' => $read, 'parameters' => array())), $read);
        }
        foreach (array('woocommerce/product-create', 'woocommerce/product-update', 'woocommerce/product-delete', 'woocommerce/order-add-note', 'woocommerce/order-update-status') as $change) {
            $refusal = ReadOnlyMode::refusal($on, ReadOnlyMode::CARRIER, array('ability_name' => $change, 'parameters' => array('id' => 1)));
            $this->assertIsString($refusal, $change);
            $this->assertStringContainsString($change, $refusal);
        }
    }

    public function testTheAdaptersOwnReadToolsStillWork(): void
    {
        $on = self::shop(true);
        $this->assertNull(ReadOnlyMode::refusal($on, 'mcp-adapter/discover-abilities', array()));
        $this->assertNull(ReadOnlyMode::refusal($on, 'mcp-adapter/get-ability-info', array('ability_name' => 'woocommerce/product-delete')), 'describing an ability is a read');
    }

    public function testAnAbilityExposedDirectlyAsAToolIsJudgedByItsOwnDeclaration(): void
    {
        $on = self::shop(true);
        $this->assertNull(ReadOnlyMode::refusal($on, 'woocommerce/products-query', array('search' => 'mug')));
        $this->assertIsString(ReadOnlyMode::refusal($on, 'woocommerce/product-delete', array('id' => 1)));
        // An argument that happens to be called ability_name does not redirect the check.
        $this->assertIsString(ReadOnlyMode::refusal($on, 'woocommerce/product-delete', array('ability_name' => 'woocommerce/products-query')));
    }

    public function testWhatCannotBeReadIsRefusedWhileOn(): void
    {
        $on = self::shop(true);
        $this->assertIsString(ReadOnlyMode::refusal($on, null, array()), 'a tool that is not backed by an ability');
        $this->assertIsString(ReadOnlyMode::refusal($on, 'unknown/ability', array()));
        $this->assertIsString(ReadOnlyMode::refusal($on, ReadOnlyMode::CARRIER, array('ability_name' => 'unknown/ability')));
        foreach (array(array(), array('ability_name' => ''), array('ability_name' => array('woocommerce/products-query')), 'woocommerce/products-query', null) as $args) {
            $this->assertIsString(ReadOnlyMode::refusal($on, ReadOnlyMode::CARRIER, $args), 'the carrier without a readable target');
        }
        // The carrier inside the carrier is not unwrapped a second time.
        $this->assertIsString(ReadOnlyMode::refusal($on, ReadOnlyMode::CARRIER, array('ability_name' => ReadOnlyMode::CARRIER, 'parameters' => array('ability_name' => 'woocommerce/products-query'))));

        $broken                = self::shop(true);
        $broken->failAbilities = new \RuntimeException('registry not ready');
        $this->assertIsString(ReadOnlyMode::refusal($broken, ReadOnlyMode::CARRIER, array('ability_name' => 'woocommerce/products-query')));
    }

    public function testTheNameIsMatchedExactly(): void
    {
        $on = self::shop(true);
        foreach (array('WooCommerce/Products-Query', ' woocommerce/products-query', "woocommerce/products-query\n") as $near) {
            $this->assertIsString(ReadOnlyMode::refusal($on, ReadOnlyMode::CARRIER, array('ability_name' => $near)), json_encode($near));
        }
    }

    public function testOnlyTheStoredValueOneSwitchesItOn(): void
    {
        foreach (array('0', '', 'yes', 1, true, null) as $value) {
            $host                                = self::shop();
            $host->options[ReadOnlyMode::OPTION] = $value;
            $this->assertFalse(ReadOnlyMode::isOn($host), json_encode($value));
        }
        $this->assertTrue(ReadOnlyMode::isOn(self::shop(true)));
    }

    public function testTheListOfAbilitiesIsReadOnlyWhenTheModeIsOn(): void
    {
        $off = self::shop();
        ReadOnlyMode::refusal($off, ReadOnlyMode::CARRIER, array('ability_name' => 'woocommerce/product-delete'));
        $this->assertSame(0, $off->abilityDetailReads, 'an agent call on a site that never switched the mode on costs one option read');
    }
}
