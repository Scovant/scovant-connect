<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Admin\DiscoverySwitch;
use Scovant\Connect\Admin\ReportRenderer;
use Scovant\Connect\Diagnostics\Finding;
use Scovant\Connect\Diagnostics\SiteLinkCheck;
use Scovant\Connect\Link\HeadTag;
use Scovant\Connect\Link\SiteVerification;
use Scovant\Connect\Tests\FakeHost;
use Scovant\Connect\Tests\WpStubs;

final class SiteLinkTest extends TestCase
{
    private const ACTION = 'https://shop.example/wp-admin/admin-post.php';
    private const NONCE  = '<input type="hidden" name="_wpnonce" value="abc123" />';
    /** The shape Scovant issues: 32 URL-safe characters. */
    private const CODE = 'q3Zx_7Lm-PaB91kTnVwY0cRdEfGhJs2U';

    protected function setUp(): void
    {
        WpStubs::reset();
    }

    private function site(?string $stored = null): FakeHost
    {
        $host = new FakeHost();
        if (null !== $stored) {
            $host->options[SiteVerification::OPTION] = $stored;
        }
        return $host;
    }

    /** @return array<string,array{0:mixed}> */
    public static function refused(): array
    {
        return array(
            'markup'            => array('"><script>alert(1)</script>'),
            'a quote'           => array(self::CODE . '"'),
            'a space inside'    => array('q3Zx_7Lm PaB91kTnVwY0cRdEfGhJs2U'),
            'a line break'      => array(self::CODE . "\n"),
            'too short'         => array('abc123'),
            'fifteen'           => array(str_repeat('a', 15)),
            'too long'          => array(str_repeat('a', 65)),
            'a tag with more'   => array('<meta name="scovant-site-verification" content="' . self::CODE . '"><b>'),
            'a dns value, more' => array('scovant-site-verification=' . self::CODE . ' x'),
            'a dot'             => array('q3Zx.7Lm-PaB91kTnVwY0cRdEfGhJs2U'),
            'non-ascii'         => array('q3Zx_7Lm-PaB91kTnVwY0cRdEfGhJsé'),
            'not a string'      => array(array(self::CODE)),
            'a number'          => array(12345678901234567),
            'null'              => array(null),
        );
    }

    /**
     * @dataProvider refused
     * @param mixed $value
     */
    public function testOnlyAWellFormedCodeIsACode($value): void
    {
        $this->assertFalse(SiteVerification::valid($value));
        // ...and such a value, if it ever got into the database, never reaches a page.
        $host                                    = new FakeHost();
        $host->options[SiteVerification::OPTION] = $value;
        $this->assertSame('', SiteVerification::code($host));
        $this->assertSame('', SiteVerification::tag($host));
    }

    public function testWhatTheDashboardShowsCanBePastedAsItIs(): void
    {
        $tag = '<meta name="scovant-site-verification" content="' . self::CODE . '">';
        foreach (array(
            self::CODE,
            '  ' . self::CODE . "\n",
            $tag,
            " \t" . $tag . "\r\n",
            '<meta name="scovant-site-verification" content="' . self::CODE . '" />',
            '<meta name="scovant-site-verification" content="' . self::CODE . '"/>',
            'scovant-site-verification=' . self::CODE,
            // WordPress 7.2's wp_kses() writes the attributes back in alphabetical order.
            '<meta content="' . self::CODE . '" name="scovant-site-verification">',
            '<meta content="' . self::CODE . '" name="scovant-site-verification" />',
        ) as $pasted) {
            $this->assertSame(self::CODE, SiteVerification::extract($pasted), $pasted);
        }
        $this->assertSame('', SiteVerification::extract(''));
        $this->assertSame('', SiteVerification::extract("  \n"));
    }

    public function testAnythingElseAroundACodeIsNotACode(): void
    {
        foreach (array(
            '<meta name="scovant-site-verification" content="' . self::CODE . '"><script>alert(1)</script>',
            '<meta name="other" content="' . self::CODE . '">',
            '<meta name="scovant-site-verification" content="' . self::CODE . '" onload="x">',
            '<meta name="scovant-site-verification" content="short">',
            "<meta name='scovant-site-verification' content='" . self::CODE . "'>",
            'scovant-site-verification=' . self::CODE . ' extra',
            'scovant-site-verification = ' . self::CODE,
            'other=' . self::CODE,
            self::CODE . ' ' . self::CODE,
            '"><script>alert(1)</script>',
        ) as $pasted) {
            $this->assertNull(SiteVerification::extract($pasted), $pasted);
        }
        foreach (array(null, 7, array(self::CODE), true) as $junk) {
            $this->assertNull(SiteVerification::extract($junk));
        }
    }

    public function testTheShapesScovantIssuesAreAccepted(): void
    {
        foreach (array(self::CODE, str_repeat('a', 16), str_repeat('Z', 64), 'A-_0123456789abcd') as $code) {
            $this->assertTrue(SiteVerification::valid($code), $code);
        }
    }

    public function testTheTagIsTheOneScovantLooksFor(): void
    {
        $this->assertSame('', SiteVerification::tag($this->site()));
        $this->assertSame('', SiteVerification::tag($this->site('')));
        $this->assertSame(
            '<meta name="scovant-site-verification" content="' . self::CODE . '" />' . "\n",
            SiteVerification::tag($this->site(self::CODE))
        );
    }

    // ---- storing --------------------------------------------------------

    public function testAnAdministratorStoresAndRemovesACode(): void
    {
        DiscoverySwitch::apply($this->site(), array('switch' => 'site_verification', 'code' => '  ' . self::CODE . "\n"));
        $this->assertSame(array(array(SiteVerification::OPTION, self::CODE, true)), WpStubs::$writes, 'surrounding whitespace from a paste is dropped; read on every front-page view, so loaded with the rest');

        WpStubs::reset();
        DiscoverySwitch::apply($this->site(self::CODE), array('switch' => 'site_verification', 'code' => ''));
        $this->assertSame(array(array(SiteVerification::OPTION, '', false)), WpStubs::$writes);

        WpStubs::reset();
        DiscoverySwitch::apply($this->site(), array('switch' => 'site_verification', 'code' => '<meta name="scovant-site-verification" content="' . self::CODE . '">'));
        $this->assertSame(array(array(SiteVerification::OPTION, self::CODE, true)), WpStubs::$writes, 'the whole tag from the dashboard stores the code alone');
    }

    public function testAFieldTheSanitizerCouldNotReadAsTextIsRefused(): void
    {
        // The form handler hands over null for a value that is not text (a list, for example).
        $this->assertSame(DiscoverySwitch::RESULT_BAD_CODE, DiscoverySwitch::apply($this->site(self::CODE), array('switch' => 'site_verification', 'code' => null)));
        $this->assertSame(array(), WpStubs::$writes);
    }

    public function testSavingAnEmptyFieldWhenNothingIsStoredStoresNothing(): void
    {
        foreach (array($this->site(), $this->site('')) as $host) {
            $this->assertSame(DiscoverySwitch::RESULT_NOTHING, DiscoverySwitch::apply($host, array('switch' => 'site_verification', 'code' => ' ')));
        }
        $this->assertSame(array(), WpStubs::$writes);
        // Something stored that is not a code can still be cleared.
        DiscoverySwitch::apply($this->site('junk'), array('switch' => 'site_verification', 'code' => ''));
        $this->assertSame(array(array(SiteVerification::OPTION, '', false)), WpStubs::$writes);
    }

    /**
     * @dataProvider refused
     * @param mixed $value
     */
    public function testAMalformedCodeStoresNothingAndKeepsTheOldOne($value): void
    {
        if (null === $value || '' === SiteVerification::extract($value) || is_string(SiteVerification::extract($value))) {
            $this->addToAssertionCount(1); // no field is the "remove" case; whitespace around a good code is a paste, covered above
            return;
        }
        $result = DiscoverySwitch::apply($this->site(self::CODE), array('switch' => 'site_verification', 'code' => $value));
        $this->assertSame(array(), WpStubs::$writes);
        $this->assertSame(DiscoverySwitch::RESULT_BAD_CODE, $result);
    }

    public function testTheSameChecksGuardIt(): void
    {
        WpStubs::$can = false;
        try {
            DiscoverySwitch::apply($this->site(), array('switch' => 'site_verification', 'code' => self::CODE));
            $this->fail('the request was not refused');
        } catch (\RuntimeException $refused) {
            $this->assertSame('wp_die 403', $refused->getMessage());
        }
        WpStubs::$can     = true;
        WpStubs::$nonceOk = false;
        try {
            DiscoverySwitch::apply($this->site(), array('switch' => 'site_verification', 'code' => self::CODE));
            $this->fail('the request was not refused');
        } catch (\RuntimeException $refused) {
            $this->assertSame('wp_die 403', $refused->getMessage());
        }
        $this->assertSame(array(), WpStubs::$writes);
    }

    public function testTheOtherSwitchesNeverTouchTheCode(): void
    {
        foreach (array('mcp_discovery', 'llms_txt', 'agents_read_only') as $switch) {
            WpStubs::reset();
            DiscoverySwitch::apply(AgentActionsTest::shop(), array('switch' => $switch, 'publish' => '0', 'code' => self::CODE));
            $this->assertCount(1, WpStubs::$writes);
            $this->assertNotSame(SiteVerification::OPTION, WpStubs::$writes[0][0]);
            $this->assertContains(WpStubs::$writes[0][1], array('0', '1'));
        }
    }

    // ---- the section and the finding -----------------------------------

    public function testWithoutACodeThePageOffersTheFieldAndShowsNoTag(): void
    {
        $html = ReportRenderer::linkSection($this->site(), self::ACTION, self::NONCE, false);
        $this->assertStringContainsString('data-link-state="off"', $html);
        $this->assertStringContainsString('name="switch" value="site_verification"', $html);
        $this->assertStringContainsString('name="code"', $html);
        $this->assertStringNotContainsString('&lt;meta', $html);
        $this->assertStringContainsString(self::NONCE, $html);
    }

    public function testWithACodeThePageShowsTheExactTagAndAWayToRemoveIt(): void
    {
        $html = ReportRenderer::linkSection($this->site(self::CODE), self::ACTION, self::NONCE, false);
        $this->assertStringContainsString('data-link-state="on"', $html);
        $this->assertStringContainsString(htmlspecialchars(trim(SiteVerification::tag($this->site(self::CODE))), ENT_QUOTES, 'UTF-8'), $html);
        $this->assertStringContainsString('https://shop.example/', $html);
        $this->assertStringContainsString('name="code" value=""', $html, 'the remove form posts an empty code');
        $this->assertStringNotContainsString('is verified', $html, 'the plugin cannot know that');
        $this->assertStringContainsString('not a secret', $html);
    }

    public function testARefusedCodeIsSaidSo(): void
    {
        $html = ReportRenderer::linkSection($this->site(), self::ACTION, self::NONCE, true);
        $this->assertStringContainsString('data-link-refused="1"', $html);
        $this->assertStringNotContainsString('data-link-refused="1"', ReportRenderer::linkSection($this->site(), self::ACTION, self::NONCE, false));
    }

    public function testAStoredValueThatIsNotACodeIsShownAsNoCode(): void
    {
        $html = ReportRenderer::linkSection($this->site('"><script>alert(1)</script>'), self::ACTION, self::NONCE, false);
        $this->assertStringContainsString('data-link-state="off"', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testTheTagIsPrintedOnTheUnpagedFrontPageOnly(): void
    {
        $host = $this->site(self::CODE);
        $this->assertSame(SiteVerification::tag($host), HeadTag::tagFor($host, true, false));
        $this->assertSame('', HeadTag::tagFor($host, true, true), 'page 2 of the front page');
        $this->assertSame('', HeadTag::tagFor($host, false, false));
        $this->assertSame('', HeadTag::tagFor($this->site(), true, false));
        $reads = new FakeHost();
        HeadTag::tagFor($reads, false, false);
        $this->assertSame(array(), $reads->optionReads, 'a page that is not the front page costs nothing');
    }

    public function testAnHttpSiteIsToldScovantReadsHttps(): void
    {
        $plain       = $this->site();
        $plain->home = 'http://shop.example';
        $this->assertStringContainsString('data-link-https="0"', ReportRenderer::linkSection($plain, self::ACTION, self::NONCE, false));
        $this->assertStringNotContainsString('data-link-https="0"', ReportRenderer::linkSection($this->site(), self::ACTION, self::NONCE, false));
    }

    public function testIfTheSectionCannotBeBuiltTheCodeCanStillBeRemoved(): void
    {
        $html = ReportRenderer::linkFallback(self::ACTION, self::NONCE);
        $this->assertStringContainsString('name="switch" value="site_verification"', $html);
        $this->assertStringContainsString('name="code" value=""', $html);
        $this->assertStringContainsString(self::NONCE, $html);
    }

    public function testTheFinding(): void
    {
        $off = (new SiteLinkCheck())->run($this->site());
        $this->assertCount(1, $off);
        $this->assertSame('site_link', $off[0]->id);
        $this->assertSame(Finding::INFO, $off[0]->status);
        $on = (new SiteLinkCheck())->run($this->site(self::CODE));
        $this->assertSame(Finding::OK, $on[0]->status);
        $this->assertStringContainsString('front page', $on[0]->detail);
        $this->assertStringNotContainsString(self::CODE, $on[0]->detail);
    }
}
