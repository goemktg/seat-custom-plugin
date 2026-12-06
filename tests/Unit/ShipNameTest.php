<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Tests\Unit;

use Goemktg\Seat\SeatCustomPlugin\Conformance\ShipName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShipNameTest extends TestCase
{
    /** @return array<string, array{0: ?string, 1: string, 2: ?int}> */
    public static function names(): array
    {
        return [
            'plain' => ['Napoc D | 10', 'Napoc D', 10],
            'no spaces' => ['Napoc D|10', 'Napoc D', 10],
            'many spaces' => ['  Napoc D   |   10  ', 'Napoc D', 10],
            'space before only' => ['Napoc D |10', 'Napoc D', 10],
            'unicode spaces' => ["Napoc D\u{00A0}|\u{3000}10", 'Napoc D', 10],
            'leading zeros' => ['Napoc D | 007', 'Napoc D', 7],
            'zero' => ['Napoc D | 0', 'Napoc D', 0],
            'big number' => ['Napoc D | 123456789', 'Napoc D', 123456789],
            'too big a number is not a number' => ['Napoc D | 1234567890', 'Napoc D | 1234567890', null],
            'no bar' => ['Napoc D', 'Napoc D', null],
            'only a bar' => ['Napoc D |', 'Napoc D |', null],
            'bar then text' => ['Napoc D | ten', 'Napoc D | ten', null],
            'digits and text' => ['Napoc D | 10a', 'Napoc D | 10a', null],
            'minus sign' => ['Napoc D | -3', 'Napoc D | -3', null],
            'decimal' => ['Napoc D | 1.5', 'Napoc D | 1.5', null],
            'full width digits are not numbers' => ["Napoc D | \u{FF11}\u{FF10}", "Napoc D | \u{FF11}\u{FF10}", null],
            'several bars: the last one counts' => ['A | B | 12', 'A | B', 12],
            'several bars, no number' => ['A | B | C', 'A | B | C', null],
            'number first, no fit name' => ['| 10', '| 10', null],
            'only a number' => ['10', '10', null],
            'case is kept' => ['napoc d | 4', 'napoc d', 4],
            'empty' => ['', '', null],
            'null' => [null, '', null],
        ];
    }

    #[DataProvider('names')]
    public function testParse(?string $name, string $fit, ?int $number): void
    {
        $this->assertSame(['fit' => $fit, 'number' => $number], ShipName::parse($name));
    }

    public function testASplitKeepsAKnownFitNameWhole(): void
    {
        $known = static fn (string $name): bool => in_array($name, ['Legion | 2', 'Napoc D'], true);

        $this->assertSame(['fit' => 'Legion | 2', 'number' => null], ShipName::split('Legion | 2', $known));
        $this->assertSame(['fit' => 'Napoc D', 'number' => 10], ShipName::split('Napoc D | 10', $known));
        $this->assertSame(['fit' => 'Other', 'number' => 3], ShipName::split('Other | 3', $known));
    }

    public function testALongNameIsParsedInBoundedTime(): void
    {
        $start = microtime(true);
        ShipName::parse(str_repeat('|', 50000) . 'x');
        ShipName::parse(str_repeat(' |', 20000) . ' 12');

        $this->assertLessThan(2.0, microtime(true) - $start);
    }
}
