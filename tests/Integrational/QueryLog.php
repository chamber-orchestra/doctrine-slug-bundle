<?php

declare(strict_types=1);

/*
 * This file is part of the ChamberOrchestra package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Tests\Integrational;

use Psr\Log\AbstractLogger;

/** Collects the SQL statements the DBAL logging middleware reports. */
final class QueryLog extends AbstractLogger
{
    /** @var list<array{sql: string, params: array<mixed>}> */
    public static array $statements = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if (isset($context['sql'])) {
            self::$statements[] = ['sql' => $context['sql'], 'params' => $context['params'] ?? []];
        }
    }
}
