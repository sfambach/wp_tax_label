<?php declare(strict_types=1);

namespace TaxmodLabel\Core;

/**
 * What the print service passes on while CUPS holds a job («Connected to printer. (QL-810W_take-993)»), read into a known kind,
 * the printer job it names and a tone: a step on the way is information, a printer that does not answer or a new try is a warning.
 * A real failure never comes this way — it ends the job as «failed».
 *
 * ⚠️ *Stefan 02.01.2027 on «Auftrag 840 am Drucker: Connected to printer.» and «… Waiting for job to complete.» standing red:
 * «Die 2 sind, denke ich, keine Fehler, die sind einfach nur Informationen, Hinweise».*
 */
final class PrinterNote
{
    /** The CUPS backend's own words (ipp, socket, usb, lpd) and the print service's, by kind. */
    private const KINDS = [
        'Connected to printer.'                     => 'connected',
        'Connecting to printer.'                    => 'connecting',
        'Waiting for job to complete.'              => 'printing',
        'Waiting for printer to become available.'  => 'waitingPrinter',
        'Waiting for printer to finish.'            => 'waitingFinish',
        'Sending data to printer.'                  => 'sending',
        'Preparing to print.'                       => 'preparing',
        'Printer is busy.'                          => 'busy',
        'The printer is busy.'                      => 'busy',
        'Looking for printer.'                      => 'looking',
        'Rendering completed'                       => 'rendered',
        'Sent to the printer'                       => 'sent',
        'The printer is not responding.'            => 'notResponding',
        'Printer is not responding.'                => 'notResponding',
        'The printer is unreachable at this time.'  => 'unreachable',
        'The printer is not connected.'             => 'unreachable',
    ];

    private const WARNINGS = ['notResponding', 'unreachable'];

    private function __construct(
        public readonly string $kind,
        public readonly string $said,
        public readonly string $job,
        public readonly ?int $percent,
        public readonly string $retry,
        public readonly string $tone,
    ) {
    }

    public static function read(string $note): self
    {
        $text  = trim($note);
        $retry = '';
        if (preg_match('/^(.*?)\s*·\s*new try (\d+\/\d+) in (\d+) s$/u', $text, $m)) {
            $text  = $m[1];
            $retry = $m[2];
        }
        $job = '';
        if (preg_match('/^(.*?)\s*\(([^()]+)\)$/u', $text, $m)) {
            $text = $m[1];
            $job  = $m[2];
        }
        $percent = null;
        if (preg_match('/^CUPS (\S+)$/u', $text, $m)) {
            $kind = 'handedToCups';
            $job  = $m[1];
        } elseif (preg_match('/^Spooling job, (\d+)% complete\.?$/u', $text, $m)) {
            $kind    = 'spooling';
            $percent = (int) $m[1];
        } else {
            $kind = self::KINDS[$text] ?? 'other';
        }

        return new self($kind, $text, $job, $percent, $retry, $retry !== '' || in_array($kind, self::WARNINGS, true) ? 'warn' : 'info');
    }
}
