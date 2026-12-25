<?php

namespace Tests\Unit;

use App\Members\SmtpAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;

/** R1-86: only an e-mail that the server had completely, and did not answer, counts as handed over. */
class SmtpAnswerHandedOverTest extends TestCase
{
    /** @return array<string, array{string, string, int, bool}> */
    public static function answers(): array
    {
        return [
            'the server is silent after the final dot' => ['Connection to "mail.example.test" timed out.', "> DATA\r\n< 354 go\r\n> .\r\n", 0, true],
            'the server refuses after the final dot' => ['Expected response code "250" but got code "550"', "> .\r\n< 550 no\r\n", 550, false],
            'the connection breaks while the e-mail is written' => ['Unable to write bytes on the wire.', "> DATA\r\n< 354 go\r\n> .\r\n", 0, false],
            'silence before the e-mail' => ['Connection to "mail.example.test" timed out.', "> RCPT TO:<x>\r\n", 0, false],
            'no connection' => ['Connection could not be established', '', 0, false],
        ];
    }

    #[DataProvider('answers')]
    public function test_it_tells_apart(string $message, string $debug, int $code, bool $expected): void
    {
        $e = new TransportException($message, $code);
        $e->appendDebug($debug);

        $this->assertSame($expected, SmtpAnswer::handedOver($e));
        $this->assertSame($expected, SmtpAnswer::handedOver(new RuntimeException('around it', 0, $e)));
    }

    public function test_any_other_error_is_not_handed_over(): void
    {
        $this->assertFalse(SmtpAnswer::handedOver(new RuntimeException('> .')));
    }
}
