<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ErrorCodeTest extends TestCase
{
    public function testEveryErrorCodeIsUsedOnceAndListed(): void
    {
        $root = dirname(__DIR__, 2);
        $used = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            preg_match_all('/\[(E-SCP-[A-Z]+-\d{3})\]/', (string) file_get_contents($file->getPathname()), $found);
            array_push($used, ...$found[1]);
        }
        preg_match_all('/^\| `(E-SCP-[A-Z]+-\d{3})` \|/m', (string) file_get_contents($root . '/docs/error-codes.md'), $listed);

        sort($used);
        $listed = $listed[1];
        sort($listed);
        $this->assertNotSame([], $used);
        $this->assertSame(array_values(array_unique($used)), $used, 'a code is used twice');
        $this->assertSame($listed, $used, 'docs/error-codes.md and src disagree');
    }
}
