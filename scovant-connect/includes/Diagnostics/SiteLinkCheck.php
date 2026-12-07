<?php
/**
 * Whether a Scovant verification code is stored, so the front page carries
 * the tag Scovant looks for. Whether Scovant accepted it cannot be known here.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

use Scovant\Connect\Link\SiteVerification;

final class SiteLinkCheck implements Check
{
    public function id(): string
    {
        return 'site_link';
    }

    public function title(): string
    {
        return __('Link to Scovant', 'scovant-connect');
    }

    public function run(Host $host): array
    {
        if ('' === SiteVerification::code($host)) {
            return array(new Finding('site_link', Finding::INFO, $this->title(), __('No verification code is stored, so this site adds nothing to its pages for Scovant.', 'scovant-connect')));
        }
        return array(new Finding('site_link', Finding::OK, $this->title(), __('A verification code is stored and its tag is added to the front page. Whether Scovant has accepted it is shown in your Scovant dashboard, not here.', 'scovant-connect')));
    }
}
