<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Repository;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\Repository;
use OsteopathieInBalance\Site\Domain\Model\ListMembership;
use OsteopathieInBalance\Site\Domain\Model\NewsletterList;
use OsteopathieInBalance\Site\Domain\Model\Subscriber;

/**
 * @method ListMembership|null findOneByConfirmationToken(string $token)
 * @method ListMembership|null findOneByUnsubscribeToken(string $token)
 */
#[Flow\Scope('singleton')]
class ListMembershipRepository extends Repository
{
    /**
     * Addresses that get the list's newsletters: active on the list *and*
     * confirmed as an address. The second half is what "Unzustellbar" and an
     * unconfirmed address hold back.
     */
    public function countReceiving(NewsletterList $list): int
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('newsletterList', $list),
                $query->equals('status', ListMembership::STATUS_ACTIVE),
                $query->equals('subscriber.status', Subscriber::STATUS_CONFIRMED)
            ))
            ->count();
    }

    public function countByStatus(NewsletterList $list, string $status): int
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('newsletterList', $list),
                $query->equals('status', $status)
            ))
            ->count();
    }

    /**
     * @return array<ListMembership>
     */
    public function findByNewsletterList(NewsletterList $list): array
    {
        $query = $this->createQuery();

        return $query->matching($query->equals('newsletterList', $list))->execute()->toArray();
    }

    /**
     * Sign-ups for one more list that were never confirmed, of addresses that
     * are confirmed otherwise (an unconfirmed address goes as a whole).
     *
     * @return array<ListMembership>
     */
    public function findStalePending(\DateTimeInterface $before): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('status', ListMembership::STATUS_PENDING),
                $query->lessThan('createdAt', $before),
                $query->logicalNot($query->equals('subscriber.status', Subscriber::STATUS_PENDING))
            ))
            ->execute()
            ->toArray();
    }

    /**
     * Lists left long ago by addresses that are still on others.
     *
     * @return array<ListMembership>
     */
    public function findStaleUnsubscribed(\DateTimeInterface $before): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('status', ListMembership::STATUS_UNSUBSCRIBED),
                $query->lessThan('unsubscribedAt', $before)
            ))
            ->execute()
            ->toArray();
    }
}
