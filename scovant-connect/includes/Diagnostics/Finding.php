<?php
/**
 * One line of the diagnostics report.
 *
 * A finding is a local hint about this WordPress install. It is not a
 * measurement of what an AI agent receives from the site.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

final class Finding
{
    public const OK          = 'ok';
    public const INFO        = 'info';
    public const ATTENTION   = 'attention';
    public const NOT_CHECKED = 'not_checked';

    public string $id;
    public string $status;
    public string $title;
    public string $detail;

    public function __construct(string $id, string $status, string $title, string $detail)
    {
        $this->id     = $id;
        $this->status = $status;
        $this->title  = $title;
        $this->detail = $detail;
    }
}
