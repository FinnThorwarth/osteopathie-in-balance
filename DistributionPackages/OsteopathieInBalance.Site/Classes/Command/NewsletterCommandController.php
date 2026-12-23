<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Command;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Cli\CommandController;
use OsteopathieInBalance\Site\Domain\Model\DispatchItem;
use OsteopathieInBalance\Site\Domain\Model\ListMembership;
use OsteopathieInBalance\Site\Domain\Model\Subscriber;
use OsteopathieInBalance\Site\Domain\Repository\DispatchItemRepository;
use OsteopathieInBalance\Site\Domain\Repository\ListMembershipRepository;
use OsteopathieInBalance\Site\Domain\Repository\NewsletterDispatchRepository;
use OsteopathieInBalance\Site\Domain\Repository\SubscriberRepository;
use OsteopathieInBalance\Site\Domain\Service\NewsletterDispatcher;
use OsteopathieInBalance\Site\Domain\Service\NewsletterListService;
use OsteopathieInBalance\Site\Domain\Service\NewsletterService;
use OsteopathieInBalance\Site\Domain\Service\SubscriptionService;

/**
 * Newsletter dispatch.
 *
 * The backend module (Verwaltung › Newsletter) offers `preview` and `queue`
 * as buttons; both go through the same {@see NewsletterService}.
 */
class NewsletterCommandController extends CommandController
{
    #[Flow\Inject]
    protected NewsletterService $newsletterService;

    #[Flow\Inject]
    protected SubscriberRepository $subscriberRepository;

    #[Flow\Inject]
    protected NewsletterDispatchRepository $dispatchRepository;

    #[Flow\Inject]
    protected DispatchItemRepository $dispatchItemRepository;

    #[Flow\Inject]
    protected NewsletterDispatcher $newsletterDispatcher;

    #[Flow\Inject]
    protected SubscriptionService $subscriptionService;

    #[Flow\Inject]
    protected NewsletterListService $listService;

    #[Flow\Inject]
    protected ListMembershipRepository $membershipRepository;

    #[Flow\InjectConfiguration(path: 'newsletter', package: 'OsteopathieInBalance.Site')]
    protected array $settings = [];

    /**
     * List the newsletters in the content repository.
     */
    public function listCommand(): void
    {
        $newsletters = $this->newsletterService->findNewsletters();
        if ($newsletters === []) {
            $this->outputLine('<comment>Keine Newsletter gefunden.</comment>');
            return;
        }

        $rows = [];
        foreach ($newsletters as $node) {
            $dispatch = $this->newsletterService->findDispatch($node);
            try {
                $list = $this->newsletterService->listOf($node)->getName();
            } catch (\RuntimeException) {
                $list = '<error>fehlt: ' . $node->getProperty('recipientList') . '</error>';
            }
            $rows[] = [
                $node->aggregateId->value,
                (string)$node->getProperty('title'),
                $list,
                $dispatch !== null ? $dispatch->getStatus() : '–',
            ];
        }

        $this->output->outputTable($rows, ['Node-ID', 'Titel', 'Liste', 'Versand']);
    }

    /**
     * List the recipient lists with their numbers.
     */
    public function listsCommand(): void
    {
        $rows = [];
        foreach ($this->listService->allLists() as $list) {
            $rows[] = [
                $list->getIdentifier(),
                $list->getName() . ($list->isDefault() ? ' (Standard)' : ''),
                $this->membershipRepository->countReceiving($list),
                $this->membershipRepository->countByStatus($list, ListMembership::STATUS_PENDING),
                $this->membershipRepository->countByStatus($list, ListMembership::STATUS_UNSUBSCRIBED),
                $list->isOpenForSignup() ? 'ja' : 'nein',
            ];
        }

        $this->output->outputTable($rows, ['Kennung', 'Name', 'Empfänger', 'Unbestätigt', 'Abgemeldet', 'Website-Anmeldung']);
    }

    /**
     * Send one test mail, without touching the queue.
     *
     * @param string $node Node aggregate id of the newsletter
     * @param string $email Where the test should go
     */
    public function previewCommand(string $node, string $email): void
    {
        $newsletter = $this->newsletterService->findNewsletter($node);
        if ($newsletter === null) {
            $this->outputLine('<error>Kein Newsletter mit der ID "%s".</error>', [$node]);
            $this->quit(1);
        }

        $this->newsletterService->sendPreview($newsletter, $this->renderMail($newsletter), $email);

        $this->outputLine('<success>Testmail an %s geschickt.</success>', [$email]);
    }

    /**
     * Prepare the send-out: render the mail once and queue every confirmed
     * recipient of the newsletter's list (inspector: "Empfängerliste").
     *
     * @param string $node Node aggregate id of the newsletter
     * @param bool $force Re-queue even if this newsletter was queued before
     */
    public function queueCommand(string $node, bool $force = false): void
    {
        $newsletter = $this->newsletterService->findNewsletter($node);
        if ($newsletter === null) {
            $this->outputLine('<error>Kein Newsletter mit der ID "%s".</error>', [$node]);
            $this->quit(1);
        }

        try {
            $dispatch = $this->newsletterService->queue($newsletter, $this->renderMail($newsletter), $force);
        } catch (\RuntimeException $exception) {
            $this->outputLine('<error>%s</error>', [$exception->getMessage()]);
            if ($this->newsletterService->findDispatch($newsletter) !== null && !$force) {
                $this->outputLine('Mit --force wird der alte Lauf verworfen und neu aufgebaut.');
            }
            $this->quit(1);
        }

        $this->outputLine('<success>%d Empfänger der Liste "%s" in der Warteschlange.</success>', [$dispatch->getItems()->count(), $dispatch->getListName()]);
        $this->outputLine('Versand starten: ./flow newsletter:dispatch');
    }

    /**
     * Send the next batch. This is the command the cron job runs.
     *
     * @param int $limit Mails to send in this run (default from settings)
     */
    public function dispatchCommand(?int $limit = null): void
    {
        foreach ($this->newsletterDispatcher->dispatch($limit) as $line) {
            $this->outputLine($line);
        }
    }

    /**
     * Numbers for one send-out, or for the list as a whole.
     *
     * @param string|null $node Node aggregate id of a newsletter
     */
    public function statsCommand(?string $node = null): void
    {
        $this->outputLine('<b>Empfänger</b>');
        $this->output->outputTable([
            ['Bestätigt', $this->subscriberRepository->countByStatus(Subscriber::STATUS_CONFIRMED)],
            ['Wartet auf Bestätigung', $this->subscriberRepository->countByStatus(Subscriber::STATUS_PENDING)],
            ['Abgemeldet', $this->subscriberRepository->countByStatus(Subscriber::STATUS_UNSUBSCRIBED)],
            ['Unzustellbar', $this->subscriberRepository->countByStatus(Subscriber::STATUS_BOUNCED)],
        ], ['Status', 'Anzahl']);

        $dispatches = $node !== null
            ? array_filter([$this->dispatchRepository->findOneByNodeAggregateId($node)])
            : $this->dispatchRepository->findAll()->toArray();

        if ($dispatches === []) {
            return;
        }

        $this->outputLine();
        $this->outputLine('<b>Versand</b>');
        $rows = [];
        foreach ($dispatches as $dispatch) {
            $rows[] = [
                $dispatch->getSubject(),
                (string)$dispatch->getListName(),
                $dispatch->getStatus(),
                $this->dispatchItemRepository->countByStatus($dispatch, DispatchItem::STATUS_SENT),
                $this->dispatchItemRepository->countByStatus($dispatch, DispatchItem::STATUS_QUEUED),
                $this->dispatchItemRepository->countByStatus($dispatch, DispatchItem::STATUS_FAILED),
            ];
        }
        $this->output->outputTable($rows, ['Newsletter', 'Liste', 'Status', 'Versendet', 'Offen', 'Fehler']);
    }

    /**
     * Housekeeping for the subscriber table. Run this daily by cron.
     *
     * Removes sign-ups nobody confirmed, and unsubscribed addresses whose
     * retention period is over — both periods are what the privacy policy
     * promises, so they must not drift apart.
     */
    public function cleanupCommand(): void
    {
        $days = (int)($this->settings['pendingLifetimeDays'] ?? 14);
        $years = (int)($this->settings['unsubscribedLifetimeYears'] ?? 3);

        $pending = $this->subscriptionService->purgeStalePending($days);
        $unsubscribed = $this->subscriptionService->purgeOldUnsubscribed($years);

        $this->outputLine('%d unbestätigte Anmeldungen älter als %d Tage gelöscht.', [$pending, $days]);
        $this->outputLine('%d abgemeldete Adressen älter als %d Jahre gelöscht.', [$unsubscribed, $years]);
        $this->outputLine('%d abgelaufene Listen-Einträge gelöscht (unbestätigt seit %d Tagen, abgemeldet seit %d Jahren).', [$this->subscriptionService->purgeStaleMemberships($days, $years), $days, $years]);
    }

    // ----------------------------------------------------------------- helpers

    /**
     * Fetch the mail body over HTTP.
     *
     * Rendering Fusion for a node needs a request; building a synthetic one in
     * the CLI is fragile, and fetching the page guarantees that the mail is
     * byte-for-byte what the archive shows. (The backend module, which has a
     * request, renders the same prototype in-process.)
     */
    private function renderMail(Node $newsletter): string
    {
        $uri = ($this->settings['renderBaseUri'] ?? $this->newsletterService->baseUri())
            . ltrim($this->newsletterService->uriPathOf($newsletter), '/') . '?variant=email';

        $context = stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true]]);
        $html = @file_get_contents($uri, false, $context);

        // ignore_errors hands us the body of an error page as well — and a
        // Fusion exception page must not go out to the whole list. Only a 200
        // with content is a rendered newsletter. (PHP 8.4+ accessor; the old
        // $http_response_header is deprecated on the 8.5 this runs on — but
        // still the only way on a container image that has not been rebuilt.)
        $headers = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : ($http_response_header ?? null);
        $statusLine = ($headers ?? [])[0] ?? '';
        if ($html === false || trim($html) === '' || !preg_match('#^HTTP/\S+\s+200\b#', $statusLine)) {
            $this->outputLine('<error>Der Newsletter konnte nicht gerendert werden: %s (%s)</error>', [$uri, $statusLine !== '' ? $statusLine : 'keine Antwort']);
            $this->quit(1);
        }

        // Docker renders through an internal port. The reader needs public URLs.
        return isset($this->settings['renderBaseUri'])
            ? str_replace($this->settings['renderBaseUri'], $this->newsletterService->baseUri(), $html)
            : $html;
    }
}
