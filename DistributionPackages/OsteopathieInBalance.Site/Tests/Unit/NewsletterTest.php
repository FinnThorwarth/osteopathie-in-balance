<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Tests\Unit;

use OsteopathieInBalance\Site\Domain\Model\NewsletterList;
use OsteopathieInBalance\Site\Domain\Model\Subscriber;
use OsteopathieInBalance\Site\Domain\Service\MailService;
use PHPUnit\Framework\TestCase;

final class NewsletterTest extends TestCase
{
    public function testConfirmationIsBoundToOneList(): void
    {
        $subscriber = new Subscriber('Mail@example.org');
        $first = new NewsletterList('praxis', 'Praxis', null, true);
        $second = new NewsletterList('termine', 'Termine', null, true);
        $a = $subscriber->join($first, false);
        $b = $subscriber->join($second, false);
        $tokenA = $a->requestConfirmation();
        $tokenB = $b->requestConfirmation();

        self::assertNotSame($tokenA, $tokenB);
        self::assertFalse($subscriber->receives($first));
        $subscriber->confirmMembership($b, '192.0.2.1');
        self::assertNull($b->getConfirmationToken());
        self::assertSame($tokenA, $a->getConfirmationToken());
        self::assertFalse($subscriber->receives($first));
        self::assertTrue($subscriber->receives($second));

        $subscriber->confirmMembership($a, '192.0.2.2');
        self::assertSame('192.0.2.1', $subscriber->getConfirmationIp());
        self::assertSame('192.0.2.2', $a->getConfirmationIp());
        self::assertTrue($subscriber->receives($first));
    }

    public function testLeavingAndRejoiningRequiresNewConsentAndRotatesLinks(): void
    {
        $subscriber = new Subscriber('mail@example.org');
        $first = new NewsletterList('praxis', 'Praxis', null, true);
        $second = new NewsletterList('termine', 'Termine', null, true);
        $a = $subscriber->join($first, true);
        $subscriber->join($second, true);
        $subscriber->confirm();
        $oldLink = $a->getUnsubscribeToken();

        $subscriber->leave($first);
        self::assertFalse($subscriber->receives($first));
        self::assertTrue($subscriber->receives($second));
        $subscriber->join($first, false)->requestConfirmation();
        self::assertFalse($subscriber->receives($first));
        $subscriber->confirmMembership($a, '192.0.2.1');
        self::assertNotSame($oldLink, $a->getUnsubscribeToken());
        $subscriber->unsubscribe();
        self::assertFalse($subscriber->receives($first));
        self::assertFalse($subscriber->receives($second));
    }

    public function testUnsubscribedAddressRejoinsOnlyListsItHasNotLeft(): void
    {
        $subscriber = new Subscriber('mail@example.org');
        $first = new NewsletterList('praxis', 'Praxis', null, true);
        $second = new NewsletterList('termine', 'Termine', null, true);
        $subscriber->join($first, true);
        $subscriber->confirm();
        $subscriber->leave($first);
        self::assertSame(Subscriber::STATUS_UNSUBSCRIBED, $subscriber->getStatus());

        self::assertFalse($subscriber->rejoin([$first]));
        self::assertSame(Subscriber::STATUS_UNSUBSCRIBED, $subscriber->getStatus());

        self::assertTrue($subscriber->rejoin([$first, $second]));
        self::assertTrue($subscriber->isConfirmed());
        self::assertNull($subscriber->getUnsubscribedAt());
        self::assertFalse($subscriber->receives($first));
        self::assertTrue($subscriber->receives($second));
    }

    public function testPlainTextPreservesActionLinks(): void
    {
        $mail = new MailService();
        $text = $mail->htmlToPlaintext('<p>Praxis &amp; Familie</p><a href="###UNSUBSCRIBE_URL###">Abmelden</a>');
        self::assertSame("Praxis & Familie\nAbmelden <###UNSUBSCRIBE_URL###>", $text);
    }

    public function testAttachmentsAreAddedToTheMail(): void
    {
        $sent = null;
        $transport = $this->createMock(\Symfony\Component\Mailer\Transport\TransportInterface::class);
        $transport->method('send')->willReturnCallback(static function ($mail) use (&$sent) {
            $sent = $mail;
            return null;
        });
        $mailer = new \Symfony\Component\Mailer\Mailer($transport);
        $mailerService = $this->createMock(\Neos\SymfonyMailer\Service\MailerService::class);
        $mailerService->method('getMailer')->willReturn($mailer);
        $mail = new MailService();
        (new \ReflectionProperty($mail, 'mailerService'))->setValue($mail, $mailerService);

        $mail->send('a@example.org', null, 'Betreff', '<p>Hallo</p>', 'Hallo', [], null, [
            ['name' => 'Übungen.pdf', 'type' => 'application/pdf', 'content' => '%PDF-Test'],
        ]);

        self::assertCount(1, $sent->getAttachments());
        self::assertSame('Übungen.pdf', $sent->getAttachments()[0]->getFilename());
        self::assertSame('%PDF-Test', $sent->getAttachments()[0]->getBody());
        self::assertStringContainsString('multipart/mixed', $sent->toString());
    }

    public function testSmtpLoginIsOnlyUsedWithPassword(): void
    {
        $mail = new MailService();
        $smtp = ['host' => 'smtp.example.org', 'port' => 465, 'username' => 'news@example.org', 'password' => ''];
        self::assertNull($mail->createSmtpTransport([]));
        self::assertNull($mail->createSmtpTransport($smtp));

        $transport = $mail->createSmtpTransport(['password' => 'p@ss:w/rd#'] + $smtp);
        self::assertNotNull($transport);
        self::assertSame('smtps://smtp.example.org', (string)$transport);
        self::assertSame('news@example.org', $transport->getUsername());
        self::assertSame('p@ss:w/rd#', $transport->getPassword());
    }
}
