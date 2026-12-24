<?php

namespace App\Mail;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\MessageConverter;

/**
 * Sends mail through Brevo's HTTPS API (MAIL_MAILER=brevo), for hosts that
 * block SMTP ports, such as Render's free plan. The from address must be a
 * verified sender in Brevo. Attachments are refused rather than dropped:
 * none of the app's emails has any.
 */
class BrevoTransport extends AbstractTransport
{
    private const ENDPOINT = 'https://api.brevo.com/v3/smtp/email';
    private const TIMEOUT_SECONDS = 10;

    public function __construct(private readonly string $apiKey)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if ($this->apiKey === '') {
            throw new TransportException('BREVO_API_KEY is not set.');
        }

        $email = MessageConverter::toEmail($message->getOriginalMessage());
        if ($email->getAttachments()) {
            throw new TransportException('The Brevo transport does not send attachments.');
        }

        $payload = array_filter([
            'sender' => self::address($email->getFrom()[0] ?? $message->getEnvelope()->getSender()),
            'to' => array_map(self::address(...), $email->getTo()),
            'cc' => array_map(self::address(...), $email->getCc()),
            'bcc' => array_map(self::address(...), $email->getBcc()),
            'replyTo' => $email->getReplyTo() ? self::address($email->getReplyTo()[0]) : null,
            'subject' => $email->getSubject(),
            'htmlContent' => $email->getHtmlBody(),
            'textContent' => $email->getTextBody(),
        ]);

        try {
            $response = Http::withHeaders(['api-key' => $this->apiKey])
                ->acceptJson()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::ENDPOINT, $payload);
        } catch (ConnectionException $e) {
            throw new TransportException('Could not reach Brevo: ' . $e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new TransportException(sprintf(
                'Brevo refused the email (HTTP %d): %s',
                $response->status(),
                $response->json('message') ?? 'no reason given',
            ));
        }

        if ($id = $response->json('messageId')) {
            $message->setMessageId($id);
        }
    }

    /** @return array{email: string, name?: string} */
    private static function address(Address $address): array
    {
        return array_filter(['email' => $address->getAddress(), 'name' => $address->getName()]);
    }

    public function __toString(): string
    {
        return 'brevo';
    }
}
