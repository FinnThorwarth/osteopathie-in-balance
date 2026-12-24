<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Service;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use OsteopathieInBalance\Site\Domain\Repository\DispatchItemRepository;
use OsteopathieInBalance\Site\Domain\Repository\NewsletterDispatchRepository;

/**
 * Works off the newsletter queue, one batch per run.
 *
 * A run holds an exclusive lock: two overlapping runs would both read the
 * same queued items and send them twice — with a cron job every five minutes
 * and a slow SMTP server that is a real possibility, not a theoretical one.
 */
#[Flow\Scope('singleton')]
class NewsletterDispatcher
{
    #[Flow\Inject]
    protected NewsletterService $newsletterService;

    #[Flow\Inject]
    protected NewsletterDispatchRepository $dispatchRepository;

    #[Flow\Inject]
    protected DispatchItemRepository $dispatchItemRepository;

    #[Flow\Inject]
    protected NewsletterAttachmentService $attachmentService;

    #[Flow\Inject]
    protected MailService $mailService;

    #[Flow\Inject]
    protected PersistenceManagerInterface $persistenceManager;

    #[Flow\InjectConfiguration(path: 'newsletter', package: 'OsteopathieInBalance.Site')]
    protected array $settings = [];

    /**
     * Send the next batch of every unfinished send-out.
     *
     * @param int|null $limit Mails per send-out in this run (default: newsletter.batchSize)
     * @return list<string> One line per send-out, for the CLI
     */
    public function dispatch(?int $limit = null): array
    {
        $lock = fopen(FLOW_PATH_DATA . 'Temporary/newsletter-dispatch.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Sperrdatei für den Newsletter-Versand lässt sich nicht anlegen.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return ['Ein anderer Versandlauf ist noch aktiv, dieser setzt aus.'];
        }

        try {
            return $this->dispatchLocked($limit ?? (int)($this->settings['batchSize'] ?? 50));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @return list<string>
     */
    private function dispatchLocked(int $limit): array
    {
        $pending = $this->dispatchRepository->findUnfinished();
        if ($pending === []) {
            return ['Nichts zu versenden.'];
        }

        $hourlyLimit = (int)($this->settings['hourlyLimit'] ?? 0);
        $remaining = $hourlyLimit > 0
            ? $hourlyLimit - $this->dispatchItemRepository->countSentSince(new \DateTimeImmutable('-1 hour'))
            : PHP_INT_MAX;

        $lines = [];
        foreach ($pending as $dispatch) {
            $items = $this->dispatchItemRepository->findQueued($dispatch, max(1, min($limit, $remaining)));

            if ($items === []) {
                $dispatch->markFinished();
                $this->dispatchRepository->update($dispatch);
                $this->persistenceManager->persistAll();
                $lines[] = sprintf('"%s" vollständig versendet.', $dispatch->getSubject());
                continue;
            }

            if ($remaining <= 0) {
                $lines[] = sprintf('"%s" wartet: Stundenlimit von %d Mails erreicht.', $dispatch->getSubject(), $hourlyLimit);
                continue;
            }

            try {
                $attachments = $this->attachmentService->readCopies($dispatch->getAttachmentIds());
            } catch (\RuntimeException $exception) {
                // Stays queued: nobody should get the mail without its files.
                $lines[] = sprintf('"%s" ausgesetzt: %s', $dispatch->getSubject(), $exception->getMessage());
                continue;
            }

            $dispatch->markSending();
            $this->dispatchRepository->update($dispatch);

            $sent = 0;
            $failed = 0;

            foreach ($items as $item) {
                $subscriber = $item->getSubscriber();

                // Somebody may have unsubscribed (or left the list) after the
                // queue was written. A send-out whose list was deleted since
                // cannot exist: deleting waits for it to finish.
                $list = $dispatch->getNewsletterList();
                if ($list === null || !$subscriber->receives($list)) {
                    $item->markFailed('Empfänger ist nicht mehr bestätigt oder nicht mehr auf der Liste');
                    $this->dispatchItemRepository->update($item);
                    $this->persistenceManager->persistAll();
                    $failed++;
                    continue;
                }

                $unsubscribeUri = $this->newsletterService->unsubscribeUri($subscriber->membershipOf($list)->getUnsubscribeToken());

                try {
                    $this->mailService->send(
                        $subscriber->getEmail(),
                        $subscriber->getName(),
                        $dispatch->getSubject(),
                        str_replace('###UNSUBSCRIBE_URL###', $unsubscribeUri, $dispatch->getHtml()),
                        str_replace('###UNSUBSCRIBE_URL###', $unsubscribeUri, $dispatch->getPlaintext()),
                        [
                            'List-Unsubscribe' => '<' . $unsubscribeUri . '>',
                            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
                        ],
                        null,
                        $attachments
                    );
                    $item->markSent();
                    $sent++;
                    $remaining--;
                } catch (\Throwable $exception) {
                    if (stripos($exception->getMessage(), 'send limit exceeded') !== false) {
                        // The mailbox is over its quota, not the address wrong: this
                        // mail and the rest stay queued for a later run.
                        $lines[] = sprintf('"%s": %d versendet, %d fehlgeschlagen. Versandlimit des Postfachs erreicht, der Rest folgt später.', $dispatch->getSubject(), $sent, $failed);
                        $this->persistenceManager->persistAll();

                        return $lines;
                    }
                    $item->markFailed($exception->getMessage());
                    $failed++;
                }

                $this->dispatchItemRepository->update($item);
                // Persist per mail: a run killed by a time limit must not
                // forget what it already sent, or the next run sends it again
                $this->persistenceManager->persistAll();
            }

            if ($this->dispatchItemRepository->findQueued($dispatch, 1) === []) {
                $dispatch->markFinished();
                $this->dispatchRepository->update($dispatch);
                $this->persistenceManager->persistAll();
            }

            $lines[] = sprintf('"%s": %d versendet, %d fehlgeschlagen.', $dispatch->getSubject(), $sent, $failed);
        }

        return $lines;
    }
}
