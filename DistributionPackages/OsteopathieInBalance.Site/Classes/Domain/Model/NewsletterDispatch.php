<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Model;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * One send-out of one newsletter document.
 *
 * @Flow\Entity
 * @ORM\Table(name="oib_newsletter_dispatch")
 */
class NewsletterDispatch
{
    public const STATUS_PREPARED = 'prepared';
    public const STATUS_SENDING = 'sending';
    public const STATUS_FINISHED = 'finished';

    /**
     * Node aggregate id of the Document.Newsletter this was rendered from.
     *
     * @var string
     * @ORM\Column(length=64)
     */
    protected $nodeAggregateId;

    /**
     * The recipient list the send-out went to. Null for a list deleted since
     * (and only then — the migration put every earlier send-out on the
     * default list); `listName` still says which one it was.
     *
     * @var NewsletterList
     * @ORM\ManyToOne
     * @ORM\JoinColumn(nullable=true, onDelete="SET NULL")
     */
    protected $newsletterList;

    /**
     * @var string
     * @ORM\Column(nullable=true)
     */
    protected $listName;

    /**
     * @var string
     */
    protected $subject;

    /**
     * The rendered mail, stored so a resumed run sends exactly what the first
     * batch sent - even if the document was edited in between.
     *
     * @var string
     * @ORM\Column(type="text")
     */
    protected $html;

    /**
     * @var string
     * @ORM\Column(type="text")
     */
    protected $plaintext;

    /**
     * Persistent resources copied for this send-out, so every batch attaches
     * the same files even if the originals are replaced in the media library.
     *
     * @var array<string>
     * @ORM\Column(type="simple_array", nullable=true)
     */
    protected $attachmentIds = [];

    /**
     * @var string
     * @ORM\Column(length=20)
     */
    protected $status = self::STATUS_PREPARED;

    /**
     * @var \DateTimeImmutable
     */
    protected $createdAt;

    /**
     * @var \DateTimeImmutable
     * @ORM\Column(nullable=true)
     */
    protected $finishedAt;

    /**
     * @var Collection<DispatchItem>
     * @phpstan-var Collection<int,DispatchItem>
     * @ORM\OneToMany(mappedBy="dispatch", cascade={"persist", "remove"})
     * @Flow\Lazy
     */
    protected $items;

    /**
     * @param array<string> $attachmentIds
     */
    public function __construct(string $nodeAggregateId, NewsletterList $newsletterList, string $subject, string $html, string $plaintext, array $attachmentIds = [])
    {
        $this->nodeAggregateId = $nodeAggregateId;
        $this->newsletterList = $newsletterList;
        $this->listName = $newsletterList->getName();
        $this->subject = $subject;
        $this->html = $html;
        $this->plaintext = $plaintext;
        $this->attachmentIds = $attachmentIds;
        $this->createdAt = new \DateTimeImmutable();
        $this->items = new ArrayCollection();
    }

    public function getNodeAggregateId(): string
    {
        return $this->nodeAggregateId;
    }

    public function getNewsletterList(): ?NewsletterList
    {
        return $this->newsletterList;
    }

    public function getListName(): ?string
    {
        return $this->newsletterList?->getName() ?? $this->listName;
    }

    /**
     * The list is being deleted; only its name stays.
     */
    public function detachList(): void
    {
        $this->listName = $this->newsletterList?->getName() ?? $this->listName;
        $this->newsletterList = null;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getHtml(): string
    {
        return $this->html;
    }

    public function getPlaintext(): string
    {
        return $this->plaintext;
    }

    /**
     * @return array<string>
     */
    public function getAttachmentIds(): array
    {
        return $this->attachmentIds ?? [];
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    /**
     * @return Collection<DispatchItem>
     * @phpstan-return Collection<int,DispatchItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    public function addItem(DispatchItem $item): void
    {
        $this->items->add($item);
    }

    public function markSending(): void
    {
        $this->status = self::STATUS_SENDING;
    }

    /**
     * Back into the queue, for another try at the failed mails.
     */
    public function reopen(): void
    {
        $this->status = self::STATUS_PREPARED;
        $this->finishedAt = null;
    }

    public function markFinished(): void
    {
        $this->status = self::STATUS_FINISHED;
        $this->finishedAt = new \DateTimeImmutable();
    }
}
