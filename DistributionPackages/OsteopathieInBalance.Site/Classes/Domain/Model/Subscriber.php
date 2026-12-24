<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Model;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * A newsletter recipient.
 *
 * The status is the state of the *address*: `confirmed` means the owner
 * clicked the opt-in link (or an editor vouched for them). Which newsletters
 * the address receives is decided by its {@see ListMembership}s — a mail of
 * a list goes to every confirmed address with an active membership there.
 * Leaving the last list turns the address `unsubscribed`, so the retention
 * rules of `newsletter:cleanup` keep working as before lists existed.
 *
 * @Flow\Entity
 * @ORM\Table(name="oib_newsletter_subscriber")
 */
class Subscriber
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_CONFIRMED = 'confirmed';
    public const STATUS_UNSUBSCRIBED = 'unsubscribed';
    public const STATUS_BOUNCED = 'bounced';

    /**
     * @var string
     * @Flow\Identity
     * @ORM\Column(unique=true)
     * @Flow\Validate(type="EmailAddress")
     */
    protected $email;

    /**
     * @var string
     * @ORM\Column(nullable=true)
     */
    protected $name;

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
     * @var \DateTimeImmutable
     * @ORM\Column(nullable=true)
     */
    protected $unsubscribedAt;

    /**
     * @var string
     * @ORM\Column(nullable=true, length=45)
     */
    protected $confirmationIp;

    /**
     * @var string
     * @ORM\Column(nullable=true, length=45)
     */
    protected $signupIp;

    /**
     * @var Collection<ListMembership>
     * @phpstan-var Collection<int,ListMembership>
     * @ORM\OneToMany(mappedBy="subscriber", cascade={"persist", "remove"}, orphanRemoval=true)
     */
    protected $memberships;

    public function __construct(string $email, ?string $name = null, ?string $signupIp = null)
    {
        $this->memberships = new ArrayCollection();
        $this->email = strtolower(trim($email));
        $this->name = $name !== null && trim($name) !== '' ? trim($name) : null;
        $this->signupIp = $signupIp;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name !== null && trim($name) !== '' ? trim($name) : null;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function getUnsubscribedAt(): ?\DateTimeImmutable
    {
        return $this->unsubscribedAt;
    }

    public function getConfirmationIp(): ?string
    {
        return $this->confirmationIp;
    }

    /**
     * Restart the opt-in for somebody who subscribed, left and came back.
     */
    public function restartOptIn(?string $signupIp = null): void
    {
        $this->status = self::STATUS_PENDING;
        $this->createdAt = new \DateTimeImmutable();
        $this->confirmedAt = null;
        $this->unsubscribedAt = null;
        $this->confirmationIp = null;
        $this->signupIp = $signupIp;
    }

    public function confirmMembership(ListMembership $membership, ?string $ip): void
    {
        if (!$this->isConfirmed()) {
            $this->markConfirmed($ip);
        }
        $membership->confirm($ip);
    }

    private function markConfirmed(?string $ip): void
    {
        $this->status = self::STATUS_CONFIRMED;
        $this->confirmedAt = new \DateTimeImmutable();
        $this->confirmationIp = $ip;
        $this->unsubscribedAt = null;
    }

    /** Explicit manual confirmation in the backend or CSV import. */
    public function confirm(?string $ip = null): void
    {
        $this->markConfirmed($ip);
        foreach ($this->memberships as $membership) {
            if ($membership->isPending()) {
                $membership->confirm($ip);
            }
        }
    }

    /**
     * An editor takes an unsubscribed address back: confirmed by hand, and
     * every list it had left is active again.
     */
    public function reactivate(): void
    {
        $this->confirm(null);
        foreach ($this->memberships as $membership) {
            if ($membership->isUnsubscribed()) {
                $membership->confirm(null);
            }
        }
    }

    /**
     * Confirmed through the opt-in link, i.e. with the IP as proof — as
     * opposed to entered or reactivated by an editor.
     */
    public function isConfirmedByOptIn(): bool
    {
        return $this->status === self::STATUS_CONFIRMED && $this->confirmationIp !== null;
    }

    /**
     * Leave every list via the editor.
     */
    public function unsubscribe(): void
    {
        $this->status = self::STATUS_UNSUBSCRIBED;
        $this->unsubscribedAt = new \DateTimeImmutable();
        foreach ($this->memberships as $membership) {
            if (!$membership->isUnsubscribed()) {
                $membership->unsubscribe();
            }
        }
    }

    public function markBounced(): void
    {
        $this->status = self::STATUS_BOUNCED;
    }

    // ------------------------------------------------------------------ lists

    /**
     * @return Collection<ListMembership>
     * @phpstan-return Collection<int,ListMembership>
     */
    public function getMemberships(): Collection
    {
        return $this->memberships;
    }

    public function membershipOf(NewsletterList $list): ?ListMembership
    {
        foreach ($this->memberships as $membership) {
            if ($membership->getNewsletterList() === $list) {
                return $membership;
            }
        }

        return null;
    }

    /**
     * Whether a newsletter of this list goes to this address.
     */
    public function receives(NewsletterList $list): bool
    {
        return $this->isConfirmed() && ($this->membershipOf($list)?->isActive() ?? false);
    }

    /**
     * Put the address on a list.
     *
     * `$confirmed` is the editor's (or the import's) word that the consent
     * exists; without it the membership waits for the opt-in link. Joining a
     * list one is already active on changes nothing.
     */
    public function join(NewsletterList $list, bool $confirmed, ?string $ip = null): ListMembership
    {
        $membership = $this->membershipOf($list);
        if ($membership === null) {
            $membership = new ListMembership($this, $list);
            $this->memberships->add($membership);
        } elseif ($membership->isActive()) {
            return $membership;
        } elseif ($membership->isUnsubscribed()) {
            $membership->restart();
        }

        if ($confirmed) {
            $membership->confirm($ip);
        }

        return $membership;
    }

    /**
     * Take an unsubscribed address back with a new consent given by hand, as
     * the import does. A list the address has left itself stays left: only
     * the other ones are joined.
     *
     * @param array<NewsletterList> $lists
     * @return bool whether the address is on any of the lists now
     */
    public function rejoin(array $lists): bool
    {
        $new = array_filter($lists, fn(NewsletterList $list): bool => $this->membershipOf($list) === null);
        if ($this->status !== self::STATUS_UNSUBSCRIBED || $new === []) {
            return false;
        }

        $this->markConfirmed(null);
        foreach ($new as $list) {
            $this->join($list, true);
        }

        return true;
    }

    /**
     * Leave one list. Once no list is left (active or waiting), the address
     * counts as unsubscribed.
     */
    public function leave(NewsletterList $list): void
    {
        $membership = $this->membershipOf($list);
        if ($membership !== null && !$membership->isUnsubscribed()) {
            $membership->unsubscribe();
        }

        if ($this->status === self::STATUS_CONFIRMED && $this->getActiveLists() === [] && $this->getPendingLists() === []) {
            $this->status = self::STATUS_UNSUBSCRIBED;
            $this->unsubscribedAt = new \DateTimeImmutable();
        }
    }

    /**
     * @return list<NewsletterList>
     */
    public function getActiveLists(): array
    {
        return $this->listsWith(ListMembership::STATUS_ACTIVE);
    }

    /**
     * @return list<NewsletterList>
     */
    public function getPendingLists(): array
    {
        return $this->listsWith(ListMembership::STATUS_PENDING);
    }

    /**
     * @return list<NewsletterList>
     */
    private function listsWith(string $status): array
    {
        $lists = [];
        foreach ($this->memberships as $membership) {
            if ($membership->getStatus() === $status) {
                $lists[] = $membership->getNewsletterList();
            }
        }

        return $lists;
    }
}
