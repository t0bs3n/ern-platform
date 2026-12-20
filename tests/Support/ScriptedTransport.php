<?php

namespace Tests\Support;

use Closure;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;

/**
 * A mail transport for tests: records every e-mail it is given (all addresses of the envelope and of the headers)
 * and fails when the test says so. No network. Invented addresses only.
 */
final class ScriptedTransport extends AbstractTransport
{
    /** @var list<array{recipients: list<string>, to: list<string>, to_names: list<string>, cc: list<string>, bcc: list<string>, subject: string, text: string, html: string, list_unsubscribe: string, list_unsubscribe_post: string}> */
    public array $messages = [];

    /** @var Closure(string): ?\Throwable|null Called with the first recipient; returns an exception to throw, or null. */
    public ?Closure $failure = null;

    protected function doSend(SentMessage $message): void
    {
        $envelope = $message->getEnvelope();
        $recipients = array_map(fn ($a) => $a->getAddress(), $envelope->getRecipients());

        if ($this->failure !== null && ($error = ($this->failure)($recipients[0] ?? '')) !== null) {
            throw $error;
        }

        $email = $message->getOriginalMessage();
        $this->messages[] = [
            'recipients' => $recipients,
            'to' => $email instanceof Email ? array_map(fn ($a) => $a->getAddress(), $email->getTo()) : [],
            'to_names' => $email instanceof Email ? array_map(fn ($a) => $a->getName(), $email->getTo()) : [],
            'cc' => $email instanceof Email ? array_map(fn ($a) => $a->getAddress(), $email->getCc()) : [],
            'bcc' => $email instanceof Email ? array_map(fn ($a) => $a->getAddress(), $email->getBcc()) : [],
            'subject' => $email instanceof Email ? (string) $email->getSubject() : '',
            'text' => $email instanceof Email ? (string) $email->getTextBody() : '',
            'html' => $email instanceof Email ? (string) $email->getHtmlBody() : '',
            'list_unsubscribe' => $email instanceof Email ? $email->getHeaders()->getHeaderBody('List-Unsubscribe') ?? '' : '',
            'list_unsubscribe_post' => $email instanceof Email ? $email->getHeaders()->getHeaderBody('List-Unsubscribe-Post') ?? '' : '',
        ];
    }

    public function __toString(): string
    {
        return 'scripted://test';
    }
}
