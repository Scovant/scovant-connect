<?php
/**
 * A group of related findings.
 *
 * @package ScovantConnect
 */

declare(strict_types=1);

namespace Scovant\Connect\Diagnostics;

interface Check
{
    /** A stable id, used for the "not checked" finding when the group fails. */
    public function id(): string;

    public function title(): string;

    /** @return Finding[] */
    public function run(Host $host): array;
}
