<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Model;

use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * One address on one recipient list.
 *
 * Each membership has its own confirmation and unsubscribe links.
 *
 * A membership is never deleted when somebody leaves a list; it is marked
 * unsubscribed and kept as proof until the retention period is over
 * (`newsletter:cleanup`).
 *
 * @Flow\Entity
 * @ORM\Table(
 *     name="oib_newsletter_listmembership",
 *     uniqueConstraints={@ORM\UniqueConstraint(name="subscriber_list", columns={"subscriber", "newsletterlist"})}
 * )
 */
class ListMembership
{
    /** Signed up for the list, confirmation link not clicked yet */
    public const STATUS_PENDING = 'pending';
    /** Receives the list's newsletters (as long as the address is confirmed) */
    public const STATUS_ACTIVE = 'active';
    public const STATUS_UNSUBSCRIBED = 'unsubscribed';

    /**
     * @var Subscriber
     * @ORM\ManyToOne(inversedBy="memberships")
     * @ORM\JoinColumn(nullable=false)
     */
    protected $subscriber;

    /**
     * @var NewsletterList
     * @ORM\ManyToOne
     * @ORM\JoinColumn(nullable=false)
     */
    protected $newsletterList;

    /**
     * @var string
     * @ORM\Column(length=20)
     */
    protected $status = self::STATUS_PENDING;

    /**
     * @var \DateTimeImmutable
     */
    protected $createdAt;

    /**
     * @var \DateTimeImmutable
     * @ORM\Column(nullable=true)
     */
    protected $confirmedAt;

    /**
     * Null for a membership set by an editor (or the import): the proof of
     * consent then lives outside the system, as for the address itself.
     *
     * @var string
     * @ORM\Column(nullable=true, length=45)
     */
    protected $confirmationIp;

    /**
     * @var \DateTimeImmutable
     * @ORM\Column(nullable=true)
     */
    protected $unsubscribedAt;

    /**
     * @var string|null
     * @ORM\Column(length=64, nullable=true, unique=true)
     */
    protected $confirmationToken;

    /**
     * @var string
     * @ORM\Column(length=64, unique=true)
     */
    protected $unsubscribeToken;

    public function __construct(Subscriber $subscriber, NewsletterList $newsletterList)
    {
        $this->subscriber = $subscriber;
        $this->newsletterList = $newsletterList;
        $this->unsubscribeToken = bin2hex(random_bytes(24));
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getSubscriber(): Subscriber
    {
        return $this->subscriber;
    }

    public function getNewsletterList(): NewsletterList
    {
        return $this->newsletterList;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isUnsubscribed(): bool
    {
        return $this->status === self::STATUS_UNSUBSCRIBED;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function getConfirmationIp(): ?string
    {
        return $this->confirmationIp;
    }

    public function getUnsubscribedAt(): ?\DateTimeImmutable
    {
        return $this->unsubscribedAt;
    }

    public function requestConfirmation(): string
    {
        $this->restart();
        $this->confirmationToken = bin2hex(random_bytes(24));

        return $this->confirmationToken;
    }

    public function getConfirmationToken(): ?string
    {
        return $this->confirmationToken;
    }

    public function getUnsubscribeToken(): string
    {
        return $this->unsubscribeToken;
    }

    public function confirm(?string $ip = null): void
    {
        $this->confirmationToken = null;
        $this->unsubscribeToken = bin2hex(random_bytes(24));
        $this->status = self::STATUS_ACTIVE;
        $this->confirmedAt = new \DateTimeImmutable();
        $this->confirmationIp = $ip;
        $this->unsubscribedAt = null;
    }

    /**
     * A new sign-up for a list the address had left: waits for the link
     * again, and the grace period for unconfirmed sign-ups starts anew.
     */
    public function restart(): void
    {
        $this->status = self::STATUS_PENDING;
        $this->createdAt = new \DateTimeImmutable();
        $this->confirmedAt = null;
        $this->confirmationIp = null;
        $this->unsubscribedAt = null;
    }

    public function unsubscribe(): void
    {
        $this->confirmationToken = null;
        $this->status = self::STATUS_UNSUBSCRIBED;
        $this->unsubscribedAt = new \DateTimeImmutable();
    }
}
