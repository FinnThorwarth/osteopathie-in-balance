<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Service;

use Neos\Flow\Annotations as Flow;
use Neos\SymfonyMailer\Service\MailerService;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Thin wrapper around the mailer so sender identity and the List-Unsubscribe
 * headers are set in exactly one place.
 */
#[Flow\Scope('singleton')]
class MailService
{
    #[Flow\Inject]
    protected MailerService $mailerService;

    #[Flow\InjectConfiguration(path: 'newsletter', package: 'OsteopathieInBalance.Site')]
    protected array $settings = [];

    private ?Mailer $smtpMailer = null;

    /**
     * @param array<string, string> $extraHeaders
     * @param list<array{name: string, type: string, content: string}> $attachments
     */
    public function send(
        string $recipientAddress,
        ?string $recipientName,
        string $subject,
        string $html,
        string $plaintext,
        array $extraHeaders = [],
        ?string $replyTo = null,
        array $attachments = []
    ): void {
        $mail = (new Email())
            ->from(new Address(
                $this->settings['senderAddress'] ?? 'mail@osteopathie-in-balance.com',
                $this->settings['senderName'] ?? 'Osteopathie in Balance'
            ))
            ->to(new Address($recipientAddress, $recipientName ?? ''))
            ->subject($subject)
            ->text($plaintext)
            ->html($html);

        if ($replyTo !== null) {
            $mail->replyTo(new Address($replyTo));
        }

        foreach ($extraHeaders as $name => $value) {
            $mail->getHeaders()->addTextHeader($name, $value);
        }

        foreach ($attachments as $attachment) {
            $mail->attach($attachment['content'], $attachment['name'], $attachment['type']);
        }

        $this->getMailer()->send($mail);
    }

    /**
     * The newsletter signs in with its own mailbox once a password is set.
     * Without one (e.g. MailHog in development) the site-wide transport is used.
     */
    private function getMailer(): Mailer
    {
        $transport = $this->createSmtpTransport($this->settings['smtp'] ?? []);
        if ($transport === null) {
            return $this->mailerService->getMailer();
        }

        // Kept for the whole batch, so not every mail needs a new login.
        return $this->smtpMailer ??= $this->mailerService->getMailer($transport);
    }

    /**
     * @param array<string, mixed> $smtp
     */
    public function createSmtpTransport(array $smtp): ?EsmtpTransport
    {
        if (empty($smtp['password'])) {
            return null;
        }

        $transport = new EsmtpTransport((string)$smtp['host'], (int)$smtp['port']);
        $transport->setRequireTls(true);
        $transport->setUsername((string)$smtp['username']);
        $transport->setPassword((string)$smtp['password']);

        return $transport;
    }

    /**
     * Plain-text fallback derived from the HTML part. Not a full converter —
     * enough so that text-only clients get something readable.
     */
    public function htmlToPlaintext(string $html): string
    {
        $text = preg_replace('/<(head|style|script)\b.*?<\/\1>/is', '', $html);
        // Links become "label <url>". The angle brackets are added only after
        // strip_tags(), which would otherwise eat "<https://…>" as a tag — that
        // silently dropped every URL from the text part, the unsubscribe link
        // included. The placeholders are STX/ETX, not NUL: strip_tags() also
        // removes NUL bytes. A link whose label already is the URL (or the
        // mailto address) is not repeated.
        $text = preg_replace_callback('/<a\b[^>]*href="([^"]*)"[^>]*>(.*?)<\/a>/is', static function (array $match): string {
            $href = $match[1];
            $label = trim(strip_tags($match[2]));
            if ($label === '') {
                return '';
            }
            if ($href === $label || $href === 'mailto:' . $label) {
                return $match[2];
            }

            return $match[2] . " \x02" . $href . "\x03";
        }, $text);
        $text = preg_replace('/<(br|div\b[^>]*|\/p|\/div|\/tr|\/h[1-6])\s*\/?>/i', "\n", $text);
        $text = strip_tags($text);
        $text = str_replace(["\x02", "\x03"], ['<', '>'], $text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+/', ' ', $text);
        $text = preg_replace('/\n\s*\n\s*\n+/', "\n\n", $text);

        return trim($text);
    }
}
