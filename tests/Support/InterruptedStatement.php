<?php

declare(strict_types=1);

namespace Xaraya\Tests\Support;

use Closure;
use PDO;
use PDOStatement;

/** Plays a concurrent request: runs a callback just before the $nth statement that contains $needle. */
final class InterruptedStatement extends PDOStatement
{
    private static string $needle = '';

    private static int $left = 0;

    private static ?Closure $then = null;

    protected function __construct() {}

    /** @param Closure(): void $then */
    public static function before(PDO $pdo, string $needle, int $nth, Closure $then): void
    {
        [self::$needle, self::$left, self::$then] = [$needle, $nth, $then];
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [self::class, []]);
    }

    /** @param array<mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $then = self::$then;
        if ($then !== null && str_contains($this->queryString, self::$needle) && --self::$left === 0) {
            self::$then = null;
            $then();
        }

        return parent::execute($params);
    }
}
