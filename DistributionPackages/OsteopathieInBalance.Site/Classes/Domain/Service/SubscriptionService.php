<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Service;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use OsteopathieInBalance\Site\Domain\Model\ListMembership;
use OsteopathieInBalance\Site\Domain\Model\NewsletterList;
use OsteopathieInBalance\Site\Domain\Model\Subscriber;
use OsteopathieInBalance\Site\Domain\Repository\DispatchItemRepository;
use OsteopathieInBalance\Site\Domain\Repository\ListMembershipRepository;
use OsteopathieInBalance\Site\Domain\Repository\SubscriberRepository;

/**
 * Double-opt-in handling.
 *
 * The service never reveals whether an address is already on the list: the
 * result of `subscribe()` looks the same either way, so the form cannot be
 * abused to test which addresses are subscribed.
 */
#[Flow\Scope('singleton')]
class SubscriptionService
{
    #[Flow\Inject]
    protected SubscriberRepository $subscriberRepository;

    #[Flow\Inject]
    protected PersistenceManagerInterface $persistenceManager;

    #[Flow\InjectConfiguration(path: 'newsletter', package: 'OsteopathieInBalance.Site')]
    protected array $settings;

    #[Flow\Inject]
    protected ListMembershipRepository $membershipRepository;

    #[Flow\Inject]
    protected DispatchItemRepository $dispatchItemRepository;

    /** Null also covers repeat submissions. Never disclose membership status. */
    public function subscribe(string $email, ?string $name, ?string $ip, NewsletterList $list): ?ListMembership
    {
        $subscriber = $this->subscriberRepository->findOneByEmail(strtolower(trim($email)));
        $isNew = $subscriber === null;
        if ($isNew) {
            $subscriber = new Subscriber($email, $name, $ip);
        } else {
            $previous = $subscriber->membershipOf($list);
            if ($subscriber->receives($list) || $subscriber->getStatus() === Subscriber::STATUS_BOUNCED
                || ($previous?->getConfirmationToken() !== null && $previous->getCreatedAt() > new \DateTimeImmutable('-5 minutes'))) {
                return null;
            }
            if (!$subscriber->isConfirmed()) {
                $subscriber->restartOptIn($ip);
                $subscriber->setName($name);
            }
        }

        $membership = $subscriber->join($list, false);
        $membership->requestConfirmation();
        if ($isNew) {
            $this->subscriberRepository->add($subscriber);
        } else {
            $this->subscriberRepository->update($subscriber);
        }
        $this->persistenceManager->persistAll();

        return $membership;
    }

    public function pending(string $token): ?ListMembership
    {
        $membership = $this->membershipRepository->findOneByConfirmationToken($token);
        $threshold = new \DateTimeImmutable(sprintf('-%d days', $this->settings['pendingLifetimeDays']));
        if (!$membership?->isPending() || $membership->getCreatedAt() < $threshold
            || !$membership->getNewsletterList()->isOpenForSignup()
            || !in_array($membership->getSubscriber()->getStatus(), [Subscriber::STATUS_PENDING, Subscriber::STATUS_CONFIRMED], true)) {
            return null;
        }

        return $membership;
    }

    public function confirm(ListMembership $membership, ?string $ip): void
    {
        $subscriber = $membership->getSubscriber();
        $subscriber->confirmMembership($membership, $ip);
        // When loaded by token the inverse collection can still be lazy.
        $this->membershipRepository->update($membership);
        $this->subscriberRepository->update($subscriber);
        $this->persistenceManager->persistAll();
    }

    public function active(string $token): ?ListMembership
    {
        $membership = $this->membershipRepository->findOneByUnsubscribeToken($token);

        return $membership?->isActive() ? $membership : null;
    }

    public function unsubscribe(ListMembership $membership): void
    {
        $subscriber = $membership->getSubscriber();
        $subscriber->leave($membership->getNewsletterList());
        // When loaded by token the inverse collection can still be lazy.
        $this->membershipRepository->update($membership);
        $this->subscriberRepository->update($subscriber);
        $this->persistenceManager->persistAll();
    }

    /**
     * Which of these addresses are on the list, active or waiting for confirmation.
     *
     * @param array<string> $emails
     * @return list<Subscriber>
     */
    public function findOnList(NewsletterList $list, array $emails): array
    {
        $found = [];
        foreach (array_unique(array_map(static fn(string $email): string => strtolower(trim($email)), $emails)) as $email) {
            $subscriber = $this->subscriberRepository->findOneByEmail($email);
            $membership = $subscriber?->membershipOf($list);
            if ($membership !== null && !$membership->isUnsubscribed()) {
                $found[] = $subscriber;
            }
        }

        return $found;
    }

    /**
     * Take many addresses off one list. Other lists stay as they are, and the
     * records are kept as proof of consent, as with a single unsubscribe.
     *
     * @param array<string> $emails
     * @return int number of addresses taken off the list
     */
    public function removeFromList(NewsletterList $list, array $emails): int
    {
        $subscribers = $this->findOnList($list, $emails);
        foreach ($subscribers as $subscriber) {
            $subscriber->leave($list);
            $this->subscriberRepository->update($subscriber);
        }
        $this->persistenceManager->persistAll();

        return count($subscribers);
    }

    /**
     * Delete an address with everything that references it: its queue rows
     * (foreign key) and, by cascade, its list memberships.
     */
    public function delete(Subscriber $subscriber): void
    {
        foreach ($this->dispatchItemRepository->findBySubscriber($subscriber) as $item) {
            $this->dispatchItemRepository->remove($item);
        }
        $this->subscriberRepository->remove($subscriber);
    }

    /**
     * Remove opt-ins nobody ever confirmed.
     *
     * @return int number of deleted records
     */
    public function purgeStalePending(int $days = 14): int
    {
        $threshold = (new \DateTimeImmutable())->modify(sprintf('-%d days', $days));
        $stale = $this->subscriberRepository->findStalePending($threshold);

        foreach ($stale as $subscriber) {
            $this->delete($subscriber);
        }
        $this->persistenceManager->persistAll();

        return count($stale);
    }

    /**
     * Drop unsubscribed addresses once the retention period is over.
     *
     * They are kept for a while so a former consent can still be proven if
     * somebody disputes having received the newsletter — but not forever.
     *
     * @return int number of deleted records
     */
    public function purgeOldUnsubscribed(int $years = 3): int
    {
        $threshold = (new \DateTimeImmutable())->modify(sprintf('-%d years', $years));
        $old = $this->subscriberRepository->findStaleUnsubscribed($threshold);

        // Through delete(): an address that once received a newsletter has
        // queue rows, and their foreign key would stop a plain remove
        foreach ($old as $subscriber) {
            $this->delete($subscriber);
        }
        $this->persistenceManager->persistAll();

        return count($old);
    }

    /**
     * The same two periods for single lists of addresses that stay: a
     * sign-up for one more list nobody confirmed, and a list left long ago.
     *
     * @return int number of deleted memberships
     */
    public function purgeStaleMemberships(int $days = 14, int $years = 3): int
    {
        $stale = [
            ...$this->membershipRepository->findStalePending((new \DateTimeImmutable())->modify(sprintf('-%d days', $days))),
            ...$this->membershipRepository->findStaleUnsubscribed((new \DateTimeImmutable())->modify(sprintf('-%d years', $years))),
        ];

        foreach ($stale as $membership) {
            $membership->getSubscriber()->getMemberships()->removeElement($membership);
            $this->membershipRepository->remove($membership);
        }
        $this->persistenceManager->persistAll();

        return count($stale);
    }
}
