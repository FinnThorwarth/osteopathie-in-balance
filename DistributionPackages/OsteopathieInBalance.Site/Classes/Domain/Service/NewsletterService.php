<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Service;

use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentGraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\ContentSubgraphInterface;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindDescendantNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\NodeType\NodeTypeCriteria;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\ResourceManagement\PersistentResource;
use Neos\Media\Domain\Model\AssetInterface;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\SubtreeTagging\NeosVisibilityConstraints;
use OsteopathieInBalance\Site\Domain\Model\DispatchItem;
use OsteopathieInBalance\Site\Domain\Model\NewsletterDispatch;
use OsteopathieInBalance\Site\Domain\Model\NewsletterList;
use OsteopathieInBalance\Site\Domain\Repository\DispatchItemRepository;
use OsteopathieInBalance\Site\Domain\Repository\NewsletterDispatchRepository;
use OsteopathieInBalance\Site\Domain\Repository\SubscriberRepository;

/** Shared document lookup, previews and queuing for the CLI and backend. */
#[Flow\Scope('singleton')]
class NewsletterService
{
    /** Larger mails are rejected by many mailboxes. */
    private const MAX_ATTACHMENT_BYTES = 10 * 1024 * 1024;

    #[Flow\Inject]
    protected NewsletterAttachmentService $attachmentService;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected SiteRepository $siteRepository;

    #[Flow\Inject]
    protected SubscriberRepository $subscriberRepository;

    #[Flow\Inject]
    protected NewsletterDispatchRepository $dispatchRepository;

    #[Flow\Inject]
    protected DispatchItemRepository $dispatchItemRepository;

    #[Flow\Inject]
    protected MailService $mailService;

    #[Flow\Inject]
    protected NewsletterListService $listService;

    #[Flow\Inject]
    protected PersistenceManagerInterface $persistenceManager;

    #[Flow\InjectConfiguration(path: 'newsletter', package: 'OsteopathieInBalance.Site')]
    protected array $settings = [];

    /**
     * Every newsletter document of the live workspace, in tree order.
     *
     * @return array<Node>
     */
    public function findNewsletters(): array
    {
        $sitesRoot = $this->contentGraph()->findRootNodeAggregateByType(NodeTypeNameFactory::forSites());
        if ($sitesRoot === null) {
            return [];
        }

        return iterator_to_array($this->subgraph()->findDescendantNodes(
            $sitesRoot->nodeAggregateId,
            FindDescendantNodesFilter::create(
                nodeTypes: NodeTypeCriteria::fromFilterString('OsteopathieInBalance.Site:Document.Newsletter')
            )
        ));
    }

    public function findNewsletter(string $aggregateId): ?Node
    {
        foreach ($this->findNewsletters() as $newsletter) {
            if ($newsletter->aggregateId->value === $aggregateId) {
                return $newsletter;
            }
        }

        return null;
    }

    public function findDispatch(Node $newsletter): ?NewsletterDispatch
    {
        return $this->dispatchRepository->findOneByNodeAggregateId($newsletter->aggregateId->value);
    }

    public function subjectOf(Node $newsletter): string
    {
        $subject = $newsletter->getProperty('subject');

        return is_string($subject) && trim($subject) !== ''
            ? $subject
            : (string)$newsletter->getProperty('title');
    }

    /**
     * The recipient list chosen in the inspector ("Empfängerliste"); empty
     * means the default list.
     *
     * @throws \RuntimeException if the chosen list was deleted since
     */
    public function listOf(Node $newsletter): NewsletterList
    {
        $identifier = $newsletter->getProperty('recipientList');

        return $this->listService->resolve(is_string($identifier) ? $identifier : null);
    }

    /**
     * The files chosen in the inspector ("Anhänge").
     *
     * @return list<PersistentResource>
     */
    public function attachmentsOf(Node $newsletter): array
    {
        $assets = $newsletter->getProperty('attachments');

        return array_values(array_map(
            static fn (AssetInterface $asset): PersistentResource => $asset->getResource(),
            is_array($assets) ? $assets : []
        ));
    }

    /**
     * @return list<PersistentResource>
     * @throws \RuntimeException if the files are too large together
     */
    private function sendableAttachmentsOf(Node $newsletter): array
    {
        $resources = $this->attachmentsOf($newsletter);
        $bytes = array_sum(array_map(static fn (PersistentResource $resource): int => (int)$resource->getFileSize(), $resources));
        if ($bytes > self::MAX_ATTACHMENT_BYTES) {
            throw new \RuntimeException(sprintf('Die Anhänge sind zusammen %s MB groß. Erlaubt sind höchstens 10 MB.', number_format($bytes / 1024 / 1024, 1, ',', '.')), 1766500001);
        }

        return $resources;
    }

    public function unsubscribeUri(string $token): string
    {
        return $this->baseUri() . 'newsletter/abmelden/' . $token;
    }

    /**
     * The document path below the site node, e.g. `/newsletter/2026/herbst`.
     */
    public function uriPathOf(Node $newsletter): string
    {
        $subgraph = $this->subgraph();
        $segments = [];
        $current = $newsletter;

        // Walk up to the site node. Its own segment is not part of the URL,
        // and it may not carry one at all — so stop one level below the
        // `Neos.Neos:Sites` root rather than relying on the segment.
        while ($current !== null) {
            $parent = $subgraph->findParentNode($current->aggregateId);
            if ($parent === null || $parent->nodeTypeName->equals(NodeTypeNameFactory::forSites())) {
                break;
            }
            $segments[] = (string)$current->getProperty('uriPathSegment');
            $current = $parent;
        }

        return '/' . implode('/', array_reverse($segments));
    }

    /**
     * Base of every absolute link the mails carry. Has to point at the live
     * domain before the first real send-out.
     */
    public function baseUri(): string
    {
        $configured = $this->settings['baseUri'] ?? null;
        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/') . '/';
        }

        return 'http://localhost:8081/';
    }

    /**
     * One test mail, the queue untouched. The unsubscribe link points at a
     * token that does not exist, so a click cannot unsubscribe anybody.
     */
    public function sendPreview(Node $newsletter, string $html, string $email): void
    {
        $this->validateMail($html);
        $html = str_replace('###UNSUBSCRIBE_URL###', $this->unsubscribeUri('test-token'), $html);

        $this->mailService->send(
            $email,
            null,
            '[Test] ' . $this->subjectOf($newsletter),
            $html,
            $this->mailService->htmlToPlaintext($html),
            [],
            null,
            $this->attachmentService->read($this->sendableAttachmentsOf($newsletter))
        );
    }

    /**
     * Store the rendered mail once and queue every recipient of the
     * newsletter's list. `newsletter:dispatch` (cron) then works the queue
     * off in batches.
     *
     * @throws \RuntimeException if the newsletter was queued before and
     *                           $force is not set, if its list is gone, or
     *                           nobody on the list is confirmed
     */
    public function queue(Node $newsletter, string $html, bool $force = false): NewsletterDispatch
    {
        $this->validateMail($html);
        $list = $this->listOf($newsletter);

        $existing = $this->findDispatch($newsletter);
        if ($existing !== null && (!$force || $existing->getStatus() !== NewsletterDispatch::STATUS_FINISHED)) {
            throw new \RuntimeException(sprintf(
                'Dieser Newsletter wurde bereits vorbereitet (Status: %s).',
                $existing->getStatus()
            ), 1758300001);
        }

        $recipients = $this->subscriberRepository->findReceiving($list);
        if ($recipients === []) {
            throw new \RuntimeException(sprintf('Die Liste „%s“ hat keine bestätigten Empfänger.', $list->getName()), 1758300002);
        }

        $attachments = $this->sendableAttachmentsOf($newsletter);
        // Fails here rather than in the cron job if a file is missing on disk.
        $this->attachmentService->read($attachments);

        if ($existing !== null) {
            $this->attachmentService->deleteCopies($existing->getAttachmentIds());
            $this->dispatchRepository->remove($existing);
            $this->persistenceManager->persistAll();
        }

        $dispatch = new NewsletterDispatch(
            $newsletter->aggregateId->value,
            $list,
            $this->subjectOf($newsletter),
            $html,
            $this->mailService->htmlToPlaintext($html),
            $this->attachmentService->copy($attachments)
        );
        $this->dispatchRepository->add($dispatch);

        foreach ($recipients as $subscriber) {
            $dispatch->addItem(new DispatchItem($dispatch, $subscriber));
        }
        $this->persistenceManager->persistAll();

        return $dispatch;
    }

    /**
     * Queue only the failed mails of a send-out again; nobody who got the
     * mail gets it twice. Addresses that left the list or were marked as
     * undeliverable since are left out.
     *
     * @return int number of mails queued again
     */
    public function retryFailed(NewsletterDispatch $dispatch): int
    {
        $list = $dispatch->getNewsletterList();
        $count = 0;
        foreach ($list === null ? [] : $this->dispatchItemRepository->findFailed($dispatch) as $item) {
            if ($item->getSubscriber()->receives($list)) {
                $item->requeue();
                $this->dispatchItemRepository->update($item);
                $count++;
            }
        }
        if ($count > 0) {
            $dispatch->reopen();
            $this->dispatchRepository->update($dispatch);
            $this->persistenceManager->persistAll();
        }

        return $count;
    }

    private function validateMail(string $html): void
    {
        if (!str_contains($html, 'href="###UNSUBSCRIBE_URL###"')) {
            throw new \RuntimeException('Versand abgebrochen. Der Abmeldelink fehlt.');
        }
    }

    private function contentGraph(): ContentGraphInterface
    {
        $site = $this->siteRepository->findDefault();

        return $this->contentRepositoryRegistry
            ->get($site->getConfiguration()->contentRepositoryId)
            ->getContentGraph(WorkspaceName::forLive());
    }

    private function subgraph(): ContentSubgraphInterface
    {
        return $this->contentGraph()->getSubgraph(
            DimensionSpacePoint::fromArray(['language' => 'de']),
            NeosVisibilityConstraints::excludeRemoved()->merge(NeosVisibilityConstraints::excludeDisabled())
        );
    }
}
