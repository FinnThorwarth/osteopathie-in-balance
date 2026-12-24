<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Controller\Backend;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAddress;
use Neos\Error\Messages\Message;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Neos\Controller\Module\AbstractModuleController;
use Neos\Neos\FrontendRouting\NodeUriBuilderFactory;
use Neos\Neos\FrontendRouting\Options;
use Neos\Neos\View\FusionView;
use Psr\Http\Message\UploadedFileInterface;
use OsteopathieInBalance\Site\Domain\Model\DispatchItem;
use OsteopathieInBalance\Site\Domain\Model\ListMembership;
use OsteopathieInBalance\Site\Domain\Model\NewsletterDispatch;
use OsteopathieInBalance\Site\Domain\Model\NewsletterList;
use OsteopathieInBalance\Site\Domain\Model\Subscriber;
use OsteopathieInBalance\Site\Domain\Repository\DispatchItemRepository;
use OsteopathieInBalance\Site\Domain\Repository\ListMembershipRepository;
use OsteopathieInBalance\Site\Domain\Repository\NewsletterListRepository;
use OsteopathieInBalance\Site\Domain\Repository\SubscriberRepository;
use OsteopathieInBalance\Site\Domain\Service\NewsletterListService;
use OsteopathieInBalance\Site\Domain\Service\NewsletterService;
use OsteopathieInBalance\Site\Domain\Service\SubscriptionService;

/**
 * Backend module "Verwaltung › Newsletter".
 *
 * Three views: the subscriber list (index — search, status and list filter,
 * confirm by hand, unsubscribe, edit lists, delete, CSV import and export,
 * taking all addresses of a CSV file off a list),
 * the recipient lists (lists — optional; with only the default list the other
 * views do not mention lists at all) and the send-outs (dispatches — one row
 * per newsletter document with test mail and "queue" buttons). The actual
 * sending stays with the cron job `newsletter:dispatch`.
 *
 * Every state change is a POST: the links Fluid builds for GET actions carry
 * no CSRF token, and a mail scanner must not be able to delete a subscriber.
 * Flow checks the token only for unsafe methods, so each such action calls
 * requireUnsafeHttpMethod() (from Neos >= 9.1.12), which answers GET with 405.
 */
class NewsletterController extends AbstractModuleController
{
    private const STATUS_LABELS = [
        Subscriber::STATUS_CONFIRMED => 'Bestätigt',
        Subscriber::STATUS_PENDING => 'Wartet auf Bestätigung',
        Subscriber::STATUS_UNSUBSCRIBED => 'Abgemeldet',
        Subscriber::STATUS_BOUNCED => 'Unzustellbar',
    ];

    private const ITEMS_PER_PAGE = 50;

    #[Flow\Inject]
    protected SubscriberRepository $subscriberRepository;

    #[Flow\Inject]
    protected DispatchItemRepository $dispatchItemRepository;

    #[Flow\Inject]
    protected NewsletterService $newsletterService;

    #[Flow\Inject]
    protected NodeUriBuilderFactory $nodeUriBuilderFactory;

    #[Flow\Inject]
    protected PersistenceManagerInterface $persistenceManager;

    #[Flow\Inject]
    protected NewsletterListService $listService;

    #[Flow\Inject]
    protected NewsletterListRepository $listRepository;

    #[Flow\Inject]
    protected ListMembershipRepository $membershipRepository;

    #[Flow\Inject]
    protected SubscriptionService $subscriptionService;

    // ------------------------------------------------------------ subscribers

    public function indexAction(string $status = '', string $searchTerm = '', string $list = ''): void
    {
        if ($status !== '' && !isset(self::STATUS_LABELS[$status])) {
            $status = '';
        }
        $currentList = $this->listService->findByIdentifier($list);
        $list = $currentList?->getIdentifier() ?? '';

        // The filter row: "Alle" plus one entry per status, each with its
        // count — within the chosen list, if there is one
        $filters = [];
        $total = 0;
        foreach (self::STATUS_LABELS as $key => $label) {
            $count = $this->subscriberRepository->countByStatus($key, $currentList);
            $total += $count;
            $filters[] = ['key' => $key, 'label' => $label, 'count' => $count, 'active' => $status === $key];
        }
        array_unshift($filters, ['key' => '', 'label' => 'Alle', 'count' => $total, 'active' => $status === '']);

        $this->view->assignMultiple([
            'subscribers' => $this->subscriberRepository->findFiltered($status, $searchTerm, $currentList),
            'status' => $status,
            'searchTerm' => $searchTerm,
            'list' => $list,
            'currentList' => $currentList,
            'lists' => $this->listService->allLists(),
            'severalLists' => $this->listService->hasSeveralLists(),
            'statusLabels' => self::STATUS_LABELS,
            'statusFilters' => $filters,
            'itemsPerPage' => self::ITEMS_PER_PAGE,
        ]);
    }

    public function newAction(): void
    {
        $this->setTitle('Newsletter · Empfänger eintragen');
        $this->assignListChoice();
    }

    /**
     * Enter an address by hand. Confirmed straight away when the editor says
     * the consent exists (an existing subscription, a note, a form) — there
     * is no opt-in mail on this path, the proof stays outside the system.
     *
     * @param array<string> $lists identifiers; none ticked (or only one list) = the default list
     */
    public function createAction(string $email, string $name = '', bool $confirmed = false, array $lists = []): void
    {
        $this->requireUnsafeHttpMethod();
        $email = strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->addFlashMessage('„%s" ist keine gültige E-Mail-Adresse.', 'Nicht eingetragen', Message::SEVERITY_ERROR, [$email]);
            $this->redirect('new');
        }

        $existing = $this->subscriberRepository->findOneByEmail($email);
        if ($existing !== null) {
            $this->addFlashMessage(
                'Die Adresse %s steht bereits in der Liste (%s).',
                'Nicht eingetragen',
                Message::SEVERITY_WARNING,
                [$email, self::STATUS_LABELS[$existing->getStatus()] ?? $existing->getStatus()]
            );
            $this->redirect('index', null, null, ['searchTerm' => $email]);
        }

        $subscriber = new Subscriber($email, $name !== '' ? $name : null, null);
        foreach ($this->chosenLists($lists) as $newsletterList) {
            $subscriber->join($newsletterList, $confirmed);
        }
        if ($confirmed) {
            $subscriber->confirm(null);
        }
        $this->subscriberRepository->add($subscriber);
        $this->persistenceManager->persistAll();

        $this->addFlashMessage(
            $confirmed
                ? '%s ist eingetragen und bekommt den nächsten Newsletter.'
                : '%s ist eingetragen und wartet auf Bestätigung. Eine Opt-in-Mail wird nicht verschickt — bestätigen Sie die Adresse hier, sobald die Zustimmung vorliegt.',
            'Eingetragen',
            Message::SEVERITY_OK,
            [$email]
        );
        $this->redirect('index', null, null, ['searchTerm' => $email]);
    }

    /**
     * Mark an address as confirmed without the opt-in link: a pending sign-up
     * whose owner confirmed by other means, or a returning unsubscriber.
     */
    public function confirmAction(Subscriber $subscriber, string $status = '', string $searchTerm = '', string $list = ''): void
    {
        $this->requireUnsafeHttpMethod();
        // Taking back an unsubscribed address restores the lists it left;
        // a pending one gets the lists it signed up for
        if ($subscriber->getStatus() === Subscriber::STATUS_UNSUBSCRIBED) {
            $subscriber->reactivate();
        } else {
            $subscriber->confirm(null);
        }
        if ($subscriber->getActiveLists() === []) {
            $subscriber->join($this->listService->defaultList(), true);
        }
        $this->subscriberRepository->update($subscriber);
        $this->addFlashMessage('%s ist bestätigt.', '', Message::SEVERITY_OK, [$subscriber->getEmail()]);
        $this->redirect('index', null, null, ['status' => $status, 'searchTerm' => $searchTerm, 'list' => $list]);
    }

    /**
     * Off every list. To take somebody off one list only, edit their lists.
     */
    public function unsubscribeAction(Subscriber $subscriber, string $status = '', string $searchTerm = '', string $list = ''): void
    {
        $this->requireUnsafeHttpMethod();
        $subscriber->unsubscribe();
        $this->subscriberRepository->update($subscriber);
        $this->addFlashMessage('%s ist abgemeldet.', '', Message::SEVERITY_OK, [$subscriber->getEmail()]);
        $this->redirect('index', null, null, ['status' => $status, 'searchTerm' => $searchTerm, 'list' => $list]);
    }

    public function editAction(Subscriber $subscriber): void
    {
        $this->setTitle('Newsletter · ' . $subscriber->getEmail());

        $rows = [];
        foreach ($this->listService->allLists() as $newsletterList) {
            $membership = $subscriber->membershipOf($newsletterList);
            $rows[] = [
                'list' => $newsletterList,
                'membership' => $membership,
                'checked' => $membership !== null && !$membership->isUnsubscribed(),
            ];
        }

        $this->view->assignMultiple([
            'subscriber' => $subscriber,
            'listRows' => $rows,
            'statusLabels' => self::STATUS_LABELS,
        ]);
    }

    /**
     * Name and lists of one address. A newly ticked list is active at once —
     * ticking it is the editor's word that the consent exists, as with
     * "Adresse eintragen". Unticking leaves the list; leaving the last one
     * unsubscribes the address.
     *
     * @param array<string> $lists identifiers of the ticked lists
     */
    public function updateAction(Subscriber $subscriber, string $name = '', array $lists = []): void
    {
        $this->requireUnsafeHttpMethod();
        $subscriber->setName($name);
        $chosen = $this->listService->resolveMany($lists);

        // Back on a list after leaving everything: that is a new consent,
        // recorded as given by hand
        if ($chosen !== [] && $subscriber->getStatus() === Subscriber::STATUS_UNSUBSCRIBED) {
            $subscriber->confirm(null);
        }
        foreach ($this->listService->allLists() as $newsletterList) {
            if (in_array($newsletterList, $chosen, true)) {
                // Saving a name change must not confirm an outstanding opt-in.
                if (!$subscriber->membershipOf($newsletterList)?->isPending()) {
                    $subscriber->join($newsletterList, true);
                }
            } elseif ($subscriber->membershipOf($newsletterList) !== null) {
                $subscriber->leave($newsletterList);
            }
        }

        $this->subscriberRepository->update($subscriber);
        $this->addFlashMessage('%s ist gespeichert.', '', Message::SEVERITY_OK, [$subscriber->getEmail()]);
        $this->redirect('index', null, null, ['searchTerm' => $subscriber->getEmail()]);
    }

    /**
     * For addresses whose mails come back. Nothing detects bounces
     * automatically — this is the editor's note that they do.
     */
    public function bounceAction(Subscriber $subscriber, string $status = '', string $searchTerm = '', string $list = ''): void
    {
        $this->requireUnsafeHttpMethod();
        $subscriber->markBounced();
        $this->subscriberRepository->update($subscriber);
        $this->addFlashMessage('%s ist als unzustellbar markiert.', '', Message::SEVERITY_OK, [$subscriber->getEmail()]);
        $this->redirect('index', null, null, ['status' => $status, 'searchTerm' => $searchTerm, 'list' => $list]);
    }

    /**
     * Deletes the record — and with it the proof of consent, which is why
     * "Abmelden" is the normal way out and this one asks twice.
     */
    public function deleteAction(Subscriber $subscriber, string $status = '', string $searchTerm = '', string $list = ''): void
    {
        $this->requireUnsafeHttpMethod();
        $this->subscriptionService->delete($subscriber);
        $this->addFlashMessage('%s ist gelöscht.', '', Message::SEVERITY_OK, [$subscriber->getEmail()]);
        $this->redirect('index', null, null, ['status' => $status, 'searchTerm' => $searchTerm, 'list' => $list]);
    }

    public function importAction(): void
    {
        $this->setTitle('Newsletter · Empfänger importieren');
        $this->assignListChoice();
    }

    /**
     * CSV import, e.g. of an existing list. One address per line, an
     * optional name in the second column; `;`, `,` and tab are recognised, a
     * header line is skipped, addresses already in the list are left alone
     * — except that, with the consent ticked, they join the chosen lists.
     * An unsubscribed address joins only lists it has not left before.
     *
     * @param array<string> $lists identifiers; none ticked (or only one list) = the default list
     */
    public function importCsvAction(?UploadedFileInterface $csv = null, bool $confirmed = false, array $lists = []): void
    {
        $this->requireUnsafeHttpMethod();
        if ($csv === null || $csv->getError() !== UPLOAD_ERR_OK || $csv->getSize() === 0) {
            $this->addFlashMessage('Bitte wählen Sie eine CSV-Datei aus.', 'Nichts importiert', Message::SEVERITY_ERROR);
            $this->redirect('import');
        }

        $rows = $this->parseCsv((string)$csv->getStream());
        $chosenLists = $this->chosenLists($lists);
        $added = 0;
        $joined = 0;
        $skipped = 0;
        $left = 0;
        $invalid = [];
        $seen = [];

        foreach ($rows as [$email, $name]) {
            $email = strtolower(trim($email));
            if ($email === '') {
                continue;
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $invalid[] = $email;
                continue;
            }
            if (isset($seen[$email])) {
                $skipped++;
                continue;
            }
            $seen[$email] = true;
            $existing = $this->subscriberRepository->findOneByEmail($email);
            if ($existing !== null) {
                $missing = array_filter($chosenLists, static fn(NewsletterList $list) => !$existing->receives($list));
                if ($confirmed && $existing->isConfirmed() && $missing !== []) {
                    foreach ($missing as $newsletterList) {
                        $existing->join($newsletterList, true);
                    }
                    $this->subscriberRepository->update($existing);
                    $joined++;
                } elseif ($confirmed && $existing->getStatus() === Subscriber::STATUS_UNSUBSCRIBED) {
                    if ($existing->rejoin($chosenLists)) {
                        $this->subscriberRepository->update($existing);
                        $joined++;
                    } else {
                        $left++;
                    }
                } else {
                    $skipped++;
                }
                continue;
            }

            $subscriber = new Subscriber($email, $name, null);
            foreach ($chosenLists as $newsletterList) {
                $subscriber->join($newsletterList, $confirmed);
            }
            if ($confirmed) {
                $subscriber->confirm(null);
            }
            $this->subscriberRepository->add($subscriber);
            $added++;
        }
        $this->persistenceManager->persistAll();

        if ($joined > 0) {
            $this->addFlashMessage(
                '%d Adressen eingetragen (%s), %d bereits eingetragene zusätzlich auf die gewählten Listen gesetzt, %d unverändert.',
                'Import abgeschlossen',
                Message::SEVERITY_OK,
                [$added, $confirmed ? 'bestätigt' : 'unbestätigt', $joined, $skipped]
            );
        } else {
            $this->addFlashMessage(
                '%d Adressen eingetragen (%s), %d waren schon in der Liste.',
                'Import abgeschlossen',
                Message::SEVERITY_OK,
                [$added, $confirmed ? 'bestätigt' : 'unbestätigt', $skipped]
            );
        }
        if ($left > 0) {
            $this->addFlashMessage(
                '%d Adressen sind von der gewählten Liste bereits abgemeldet und bleiben es. Liegt eine neue Einwilligung vor, setzen Sie die Adresse unter „Bearbeiten“ wieder auf die Liste.',
                'Nicht importiert',
                Message::SEVERITY_WARNING,
                [$left]
            );
        }
        if ($invalid !== []) {
            $this->addFlashMessage(
                '%d Zeilen übersprungen, keine gültige Adresse: %s',
                'Nicht importiert',
                Message::SEVERITY_WARNING,
                [count($invalid), implode(', ', array_slice($invalid, 0, 10)) . (count($invalid) > 10 ? ', …' : '')]
            );
        }
        $this->redirect('index');
    }

    public function removalAction(string $list = ''): void
    {
        $this->setTitle('Newsletter · Empfänger per CSV entfernen');
        $this->assignListChoice();
        $this->view->assign('list', $list);
    }

    /**
     * First step of taking the addresses of a CSV file off a list: only
     * counts, so a wrong file or list is noticed before anything changes.
     */
    public function previewRemovalAction(?UploadedFileInterface $csv = null, string $list = ''): void
    {
        $this->requireUnsafeHttpMethod();
        $newsletterList = $this->requireRemovalList($list);
        if ($csv === null || $csv->getError() !== UPLOAD_ERR_OK || $csv->getSize() === 0) {
            $this->addFlashMessage('Bitte wählen Sie eine CSV-Datei aus.', 'Nichts entfernt', Message::SEVERITY_ERROR);
            $this->redirect('removal', null, null, ['list' => $list]);
        }

        $emails = [];
        $invalid = [];
        foreach ($this->parseCsv((string)$csv->getStream()) as [$email]) {
            $email = strtolower(trim($email));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $invalid[] = $email;
            } else {
                $emails[$email] = $email;
            }
        }
        $found = array_map(
            static fn(Subscriber $subscriber): string => $subscriber->getEmail(),
            $this->subscriptionService->findOnList($newsletterList, array_values($emails))
        );

        $this->setTitle('Newsletter · Empfänger per CSV entfernen');
        $this->view->assignMultiple([
            'newsletterList' => $newsletterList,
            'emails' => implode("\n", $found),
            'examples' => implode(', ', array_slice($found, 0, 10)) . (count($found) > 10 ? ', …' : ''),
            'found' => count($found),
            'notFound' => count($emails) - count($found),
            'invalid' => count($invalid),
        ]);
    }

    /**
     * @param string $emails the addresses found by the preview, one per line
     */
    public function removeFromListAction(string $list, string $emails): void
    {
        $this->requireUnsafeHttpMethod();
        $newsletterList = $this->requireRemovalList($list);
        $removed = $this->subscriptionService->removeFromList($newsletterList, preg_split('/\s+/', $emails, -1, PREG_SPLIT_NO_EMPTY) ?: []);

        $this->addFlashMessage('%d Adressen sind von der Liste „%s“ entfernt.', 'Entfernt', Message::SEVERITY_OK, [$removed, $newsletterList->getName()]);
        $this->redirect('index', null, null, ['list' => $list]);
    }

    /**
     * The current list (or the filtered part of it) as a CSV download.
     */
    public function exportAction(string $status = '', string $searchTerm = '', string $list = ''): string
    {
        $currentList = $this->listService->findByIdentifier($list);
        if (($list !== '' && $currentList === null) || ($status !== '' && !isset(self::STATUS_LABELS[$status]))) {
            $this->redirect('index');
        }
        $out = fopen('php://temp', 'r+');
        // BOM, so Excel reads the umlauts
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['E-Mail', 'Name', 'Status', 'Angemeldet am', 'Bestätigt am', 'Bestätigungs-IP', 'Abgemeldet am', 'Listen', 'Listen (unbestätigt)'], ';', '"', '');
        $names = static fn(array $lists) => implode(', ', array_map(static fn(NewsletterList $l) => $l->getName(), $lists));
        foreach ($this->subscriberRepository->findFiltered($status, $searchTerm, $currentList) as $subscriber) {
            $fields = [
                $subscriber->getEmail(),
                (string)$subscriber->getName(),
                self::STATUS_LABELS[$subscriber->getStatus()] ?? $subscriber->getStatus(),
                $subscriber->getCreatedAt()->format('d.m.Y H:i'),
                $subscriber->getConfirmedAt()?->format('d.m.Y H:i') ?? '',
                (string)$subscriber->getConfirmationIp(),
                $subscriber->getUnsubscribedAt()?->format('d.m.Y H:i') ?? '',
                $names($subscriber->getActiveLists()),
                $names($subscriber->getPendingLists()),
            ];
            // Spreadsheet applications can interpret user-provided cells as formulas.
            $cells = array_map(static fn(string $cell) => preg_match('/^\s*[=+@-]/', $cell) ? "'" . $cell : $cell, $fields);
            fputcsv($out, $cells, ';', '"', '');
        }
        rewind($out);

        $filename = 'newsletter-empfaenger-' . date('Y-m-d')
            . ($currentList !== null ? '-' . $currentList->getIdentifier() : '')
            . ($status !== '' ? '-' . $status : '') . '.csv';
        $this->response->setContentType('text/csv; charset=utf-8');
        $this->response->setHttpHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');

        return (string)stream_get_contents($out);
    }

    // ----------------------------------------------------------------- lists

    public function listsAction(): void
    {
        $this->setTitle('Newsletter · Listen');

        $rows = [];
        foreach ($this->listService->allLists() as $newsletterList) {
            $rows[] = [
                'list' => $newsletterList,
                'receiving' => $this->membershipRepository->countReceiving($newsletterList),
                'pending' => $this->membershipRepository->countByStatus($newsletterList, ListMembership::STATUS_PENDING),
                'unsubscribed' => $this->membershipRepository->countByStatus($newsletterList, ListMembership::STATUS_UNSUBSCRIBED),
            ];
        }

        $this->view->assign('rows', $rows);
    }

    public function newListAction(): void
    {
        $this->setTitle('Newsletter · Neue Liste');
    }

    public function createListAction(string $name, string $description = '', bool $openForSignup = false): void
    {
        $this->requireUnsafeHttpMethod();
        try {
            $newsletterList = $this->listService->create($name, $description, $openForSignup);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlashMessage('%s', 'Nicht angelegt', Message::SEVERITY_ERROR, [$exception->getMessage()]);
            $this->redirect('newList');
        }

        $this->addFlashMessage(
            'Die Liste „%s“ ist angelegt. Adressen kommen über „Listen bearbeiten“ in der Empfängerliste, den CSV-Import%s darauf.',
            'Liste angelegt',
            Message::SEVERITY_OK,
            [$newsletterList->getName(), $newsletterList->isOpenForSignup() ? ' oder ein Anmeldeformular auf der Website' : '']
        );
        $this->redirect('lists');
    }

    public function editListAction(NewsletterList $newsletterList): void
    {
        $this->setTitle('Newsletter · ' . $newsletterList->getName());
        $this->view->assign('newsletterList', $newsletterList);
    }

    public function updateListAction(NewsletterList $newsletterList, string $name, string $description = '', bool $openForSignup = false): void
    {
        $this->requireUnsafeHttpMethod();
        if (trim($name) === '') {
            $this->addFlashMessage('Die Liste braucht einen Namen.', 'Nicht gespeichert', Message::SEVERITY_ERROR);
            $this->redirect('editList', null, null, ['newsletterList' => $newsletterList]);
        }
        $newsletterList->setName($name);
        $newsletterList->setDescription($description);
        $newsletterList->setOpenForSignup($openForSignup);
        $this->listRepository->update($newsletterList);

        $this->addFlashMessage('Die Liste „%s“ ist gespeichert.', '', Message::SEVERITY_OK, [$newsletterList->getName()]);
        $this->redirect('lists');
    }

    public function makeDefaultListAction(NewsletterList $newsletterList): void
    {
        $this->requireUnsafeHttpMethod();
        $this->listService->makeDefault($newsletterList);
        $this->addFlashMessage(
            '„%s“ ist jetzt die Standardliste: Die Anmeldung unten auf jeder Seite und jeder Newsletter ohne eigene Liste gehen an sie.',
            '',
            Message::SEVERITY_OK,
            [$newsletterList->getName()]
        );
        $this->redirect('lists');
    }

    public function deleteListAction(NewsletterList $newsletterList): void
    {
        $this->requireUnsafeHttpMethod();
        try {
            $this->listService->delete($newsletterList);
        } catch (\RuntimeException $exception) {
            $this->addFlashMessage('%s', 'Nicht gelöscht', Message::SEVERITY_ERROR, [$exception->getMessage()]);
            $this->redirect('lists');
        }

        $this->addFlashMessage('Die Liste „%s“ ist gelöscht.', '', Message::SEVERITY_OK, [$newsletterList->getName()]);
        $this->redirect('lists');
    }

    // -------------------------------------------------------------- dispatch

    public function dispatchesAction(): void
    {
        $this->setTitle('Newsletter · Versand');

        $nodeUriBuilder = $this->nodeUriBuilderFactory->forActionRequest($this->request);
        $recipientCounts = [];
        $rows = [];
        foreach ($this->newsletterService->findNewsletters() as $node) {
            $dispatch = $this->newsletterService->findDispatch($node);
            $publishedAt = $node->getProperty('publishedAt');
            try {
                $newsletterList = $this->newsletterService->listOf($node);
                $listError = null;
                $recipientCounts[$newsletterList->getIdentifier()] ??= $this->membershipRepository->countReceiving($newsletterList);
            } catch (\RuntimeException $exception) {
                $newsletterList = null;
                $listError = $exception->getMessage();
            }
            $rows[] = [
                'list' => $newsletterList,
                'listError' => $listError,
                'recipients' => $newsletterList !== null ? $recipientCounts[$newsletterList->getIdentifier()] : 0,
                'id' => $node->aggregateId->value,
                'title' => (string)$node->getProperty('title'),
                'subject' => $this->newsletterService->subjectOf($node),
                'attachments' => implode(', ', array_map(static fn ($resource): string => $resource->getFilename(), $this->newsletterService->attachmentsOf($node))),
                'publishedAt' => $publishedAt instanceof \DateTimeInterface ? $publishedAt : null,
                'uri' => (string)$nodeUriBuilder->uriFor(NodeAddress::fromNode($node), Options::createForceAbsolute()),
                'dispatch' => $dispatch,
                'sent' => $dispatch ? $this->dispatchItemRepository->countByStatus($dispatch, DispatchItem::STATUS_SENT) : 0,
                'queued' => $dispatch ? $this->dispatchItemRepository->countByStatus($dispatch, DispatchItem::STATUS_QUEUED) : 0,
                'failed' => $dispatch ? $this->dispatchItemRepository->countByStatus($dispatch, DispatchItem::STATUS_FAILED) : 0,
            ];
        }

        $this->view->assignMultiple([
            'newsletters' => array_reverse($rows),
            'severalLists' => $this->listService->hasSeveralLists(),
            'dispatchStatusLabels' => [
                NewsletterDispatch::STATUS_PREPARED => 'In der Warteschlange',
                NewsletterDispatch::STATUS_SENDING => 'Wird versendet',
                NewsletterDispatch::STATUS_FINISHED => 'Versendet',
            ],
            'batchSize' => (int)($this->settings['newsletter']['batchSize'] ?? 50),
            'hourlyLimit' => (int)($this->settings['newsletter']['hourlyLimit'] ?? 0),
        ]);
    }

    public function previewAction(string $node, string $email): void
    {
        $this->requireUnsafeHttpMethod();
        $newsletter = $this->requireNewsletter($node);
        $email = trim($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->addFlashMessage('„%s" ist keine gültige E-Mail-Adresse.', 'Keine Testmail', Message::SEVERITY_ERROR, [$email]);
            $this->redirect('dispatches');
        }

        try {
            $this->newsletterService->sendPreview($newsletter, $this->renderMail($newsletter), $email);
        } catch (\Throwable $exception) {
            $this->addFlashMessage('%s', 'Testmail fehlgeschlagen', Message::SEVERITY_ERROR, [$exception->getMessage()]);
            $this->redirect('dispatches');
        }

        $this->addFlashMessage('Testmail an %s geschickt.', '', Message::SEVERITY_OK, [$email]);
        $this->redirect('dispatches');
    }

    /**
     * Render once, queue every confirmed recipient. The cron job does the
     * rest — nothing leaves the server from this request.
     */
    public function queueAction(string $node, bool $force = false): void
    {
        $this->requireUnsafeHttpMethod();
        $newsletter = $this->requireNewsletter($node);

        try {
            $dispatch = $this->newsletterService->queue($newsletter, $this->renderMail($newsletter), $force);
        } catch (\Throwable $exception) {
            $this->addFlashMessage('%s', 'Nicht in die Warteschlange gestellt', Message::SEVERITY_ERROR, [$exception->getMessage()]);
            $this->redirect('dispatches');
        }

        $this->addFlashMessage(
            '%d Empfänger in der Warteschlange. Der Versand beginnt mit dem nächsten Lauf des Cron-Jobs.',
            'Versand vorbereitet',
            Message::SEVERITY_OK,
            [$dispatch->getItems()->count()]
        );
        $this->redirect('dispatches');
    }

    /**
     * Another try at the mails that failed, without sending anything twice.
     */
    public function retryFailedAction(string $node): void
    {
        $this->requireUnsafeHttpMethod();
        $dispatch = $this->newsletterService->findDispatch($this->requireNewsletter($node));
        $count = $dispatch !== null ? $this->newsletterService->retryFailed($dispatch) : 0;

        if ($count === 0) {
            $this->addFlashMessage('Von den fehlgeschlagenen Adressen steht keine mehr als bestätigt auf der Liste.', 'Nichts zu wiederholen', Message::SEVERITY_WARNING);
        } else {
            $this->addFlashMessage('%d fehlgeschlagene Mails sind wieder in der Warteschlange.', 'Neuer Versuch', Message::SEVERITY_OK, [$count]);
        }
        $this->redirect('dispatches');
    }

    // --------------------------------------------------------------- helpers

    /**
     * The list checkboxes of "Adresse eintragen" and the import — only
     * shown with more than one list.
     */
    private function assignListChoice(): void
    {
        $this->view->assignMultiple([
            'lists' => $this->listService->allLists(),
            'severalLists' => $this->listService->hasSeveralLists(),
            'defaultList' => $this->listService->defaultList(),
        ]);
    }

    /**
     * @param array<string> $identifiers
     * @return array<NewsletterList> the ticked lists, the default list if none
     */
    private function chosenLists(array $identifiers): array
    {
        return $this->listService->resolveMany($identifiers) ?: [$this->listService->defaultList()];
    }

    /**
     * Unlike the import this never falls back to the default list.
     */
    private function requireRemovalList(string $identifier): NewsletterList
    {
        $newsletterList = $this->listService->findByIdentifier($identifier);
        if ($newsletterList === null) {
            $this->addFlashMessage('Bitte wählen Sie eine Liste aus.', 'Nichts entfernt', Message::SEVERITY_ERROR);
            $this->redirect('removal');
        }

        return $newsletterList;
    }

    private function requireNewsletter(string $aggregateId): Node
    {
        $newsletter = $this->newsletterService->findNewsletter($aggregateId);
        if ($newsletter === null) {
            $this->addFlashMessage('Diesen Newsletter gibt es nicht (mehr) im Live-Arbeitsbereich.', '', Message::SEVERITY_ERROR);
            $this->redirect('dispatches');
        }

        return $newsletter;
    }

    /**
     * The same Fusion prototype the CLI fetches as `?variant=email`, rendered
     * in this request. The cache is off so no fragment of the web variant
     * of the page can leak into the mail.
     */
    private function renderMail(Node $newsletter): string
    {
        $view = new FusionView();
        $view->setOption('enableContentCache', false);
        $view->setFusionPath('newsletterEmail');
        $view->assign('request', $this->request);
        $view->assign('value', $newsletter);

        return (string)$view->render();
    }

    /**
     * @return array<array{0: string, 1: string|null}>
     */
    private function parseCsv(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $rows = [];

        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $delimiter = str_contains($line, ';') ? ';' : (str_contains($line, "\t") ? "\t" : ',');
            $cells = array_map('trim', str_getcsv($line, $delimiter, '"', ''));

            // A header line: nothing that looks like an address in it
            if ($index === 0 && !array_filter($cells, static fn(string $cell) => str_contains($cell, '@'))) {
                continue;
            }

            // Address in the first column, name in the second — unless the
            // columns come the other way round
            $email = $cells[0] ?? '';
            $name = $cells[1] ?? null;
            if (!str_contains($email, '@') && $name !== null && str_contains($name, '@')) {
                [$email, $name] = [$name, $email];
            }
            $rows[] = [$email, $name !== null && $name !== '' ? $name : null];
        }

        return $rows;
    }
}
