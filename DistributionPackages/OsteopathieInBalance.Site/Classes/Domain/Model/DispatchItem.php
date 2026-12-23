<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Model;

use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * One newsletter to one recipient.
 *
 * Sending is queued rather than done in a single pass: the list grows, mail
 * servers rate-limit, and a crash halfway through must not send the newsletter
 * twice to the first half of the list.
 *
 * @Flow\Entity
 * @ORM\Table(name="oib_newsletter_dispatchitem")
 */
class DispatchItem
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';

    /**
     * @var NewsletterDispatch
     * @ORM\ManyToOne(inversedBy="items")
     */
    protected $dispatch;

    /**
     * @var Subscriber
     * @ORM\ManyToOne
     */
    protected $subscriber;

    /**
     * @var string
     * @ORM\Column(length=20)
     */
    protected $status = self::STATUS_QUEUED;

    /**
     * @var \DateTimeImmutable
     * @ORM\Column(nullable=true)
     */
    protected $sentAt;

    /**
     * @var string
     * @ORM\Column(type="text", nullable=true)
     */
    protected $error;

    /**
     * @var integer
     */
    protected $attempts = 0;

    public function __construct(NewsletterDispatch $dispatch, Subscriber $subscriber)
    {
        $this->dispatch = $dispatch;
        $this->subscriber = $subscriber;
    }

    public function getDispatch(): NewsletterDispatch
    {
        return $this->dispatch;
    }

    public function getSubscriber(): Subscriber
    {
        return $this->subscriber;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getSentAt(): ?\DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function markSent(): void
    {
        $this->status = self::STATUS_SENT;
        $this->sentAt = new \DateTimeImmutable();
        $this->error = null;
        $this->attempts++;
    }

    public function markFailed(string $error): void
    {
        $this->status = self::STATUS_FAILED;
        $this->error = substr($error, 0, 2000);
        $this->attempts++;
    }

    public function requeue(): void
    {
        $this->status = self::STATUS_QUEUED;
    }
}
