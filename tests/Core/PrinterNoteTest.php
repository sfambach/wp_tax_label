<?php declare(strict_types=1);

namespace TaxmodLabel\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodLabel\Core\PrinterNote;

/** Stefan 02.01.2027: what CUPS says on the way is information, not an error. */
final class PrinterNoteTest extends TestCase
{
    #[Test]
    public function the_steps_on_the_way_are_information(): void
    {
        $connected = PrinterNote::read('Connected to printer. (QL-810W_take-993)');
        self::assertSame(['connected', 'QL-810W_take-993', 'info'], [$connected->kind, $connected->job, $connected->tone]);

        $printing = PrinterNote::read('Waiting for job to complete. (QL-810W_take-993)');
        self::assertSame(['printing', 'info'], [$printing->kind, $printing->tone]);

        $cups = PrinterNote::read('CUPS QL-810W_take-993');
        self::assertSame(['handedToCups', 'QL-810W_take-993'], [$cups->kind, $cups->job]);

        $spooling = PrinterNote::read('Spooling job, 40% complete. (Phomemo_M220L-990)');
        self::assertSame(['spooling', 40], [$spooling->kind, $spooling->percent]);
    }

    #[Test]
    public function a_printer_that_does_not_answer_or_a_new_try_is_a_warning(): void
    {
        self::assertSame('warn', PrinterNote::read('The printer is not responding. (QL-810W_take-993)')->tone);

        $retry = PrinterNote::read('pending (QL-810W_take-993) · new try 2/3 in 20 s');
        self::assertSame(['other', 'pending', '2/3', 'warn'], [$retry->kind, $retry->said, $retry->retry, $retry->tone]);
    }

    #[Test]
    public function unknown_words_stay_as_they_are(): void
    {
        $other = PrinterNote::read('Printing page 1, 50% (QL-810W_take-993)');
        self::assertSame(['other', 'Printing page 1, 50%', 'info'], [$other->kind, $other->said, $other->tone]);
    }
}
