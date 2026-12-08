<?php

declare(strict_types=1);

namespace Scovant\Connect\Tests;

/** What the stubbed WordPress functions in tests/bootstrap.php answer and record. */
final class WpStubs
{
    public static bool $can = true;
    public static bool $nonceOk = true;
    /** @var array<int,array{0:string,1:mixed,2:mixed}> */
    public static array $writes = array();
    /** @var string[] */
    public static array $capabilityChecks = array();
    /** @var string[] */
    public static array $nonceChecks = array();
    /** @var array<int,mixed> */
    public static array $nonceValues = array();
    /** @var array<int,array{0:string,1:mixed,2:int,3:int}> */
    public static array $filters = array();

    public static function reset(): void
    {
        self::$can              = true;
        self::$nonceOk          = true;
        self::$writes           = array();
        self::$capabilityChecks = array();
        self::$nonceChecks      = array();
        self::$nonceValues      = array();
        self::$filters          = array();
    }
}
