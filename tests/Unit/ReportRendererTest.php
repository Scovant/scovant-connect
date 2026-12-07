<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Scovant\Connect\Admin\ReportRenderer;
use Scovant\Connect\Diagnostics\Finding;

final class ReportRendererTest extends TestCase
{
    public function testEveryFindingIsRenderedWithItsStatusLabel(): void
    {
        $html = ReportRenderer::render(
            array(
                new Finding('https', Finding::OK, 'HTTPS', 'Fine.'),
                new Finding('sitemap', Finding::ATTENTION, 'Sitemap', 'Missing.'),
                new Finding('llms_txt', Finding::INFO, 'llms.txt', 'Optional.'),
                new Finding('abilities_api', Finding::NOT_CHECKED, 'Abilities API', 'Could not run.'),
            )
        );
        foreach (array('HTTPS', 'Sitemap', 'llms.txt', 'Abilities API', 'Fine.', 'Missing.') as $text) {
            $this->assertStringContainsString($text, $html);
        }
        foreach (array('OK', 'Needs attention', 'Note', 'Not checked') as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertStringContainsString('data-finding="sitemap"', $html);
    }

    public function testSiteControlledTextIsEscaped(): void
    {
        $html = ReportRenderer::render(
            array(new Finding('x', Finding::INFO, '<b>t</b>', 'Active: <script>alert(1)</script> 1.0.'))
        );
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>t</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testThePageSaysWhatTheseChecksAreAndAreNot(): void
    {
        $html = ReportRenderer::render(array());
        $this->assertStringContainsString('read from this WordPress install', $html);
        $this->assertStringContainsString('sends nothing to Scovant', $html);
        $this->assertStringContainsString('https://scovant.com/scan', $html);
        $this->assertStringContainsString('rel="noopener noreferrer"', $html);
        foreach (array('score', 'rating', 'grade') as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $html);
        }
    }

    public function testAnUnknownStatusIsShownAsNotChecked(): void
    {
        $html = ReportRenderer::render(array(new Finding('x', 'weird', 'T', 'D')));
        $this->assertStringContainsString('Not checked', $html);
    }
}
