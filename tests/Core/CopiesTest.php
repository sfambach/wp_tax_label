<?php declare(strict_types=1);

namespace TaxmodLabel\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodLabel\Core\Copies;

/** Nacht-Review 12.12., Nr. 28: the dialog's «Anzahl» is a whole number from 1 on, or it is refused — never guessed. */
final class CopiesTest extends TestCase
{
    public function testAWholeNumberIsTakenAsTyped(): void
    {
        self::assertSame(1, Copies::typed('1'));
        self::assertSame(12, Copies::typed(' 12 '));
        self::assertSame(2, Copies::typed('2,0'));
    }

    public function testWhatIsNoWholeNumberFromOneOnIsNoAnswer(): void
    {
        self::assertNull(Copies::typed('1,5'));
        self::assertNull(Copies::typed('abc'));
        self::assertNull(Copies::typed(''));
        self::assertNull(Copies::typed('0'));
        self::assertNull(Copies::typed('-3'));
    }
}
