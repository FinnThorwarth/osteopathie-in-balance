<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Repository;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\Repository;
use OsteopathieInBalance\Site\Domain\Model\DispatchItem;
use OsteopathieInBalance\Site\Domain\Model\NewsletterDispatch;
use OsteopathieInBalance\Site\Domain\Model\Subscriber;

#[Flow\Scope('singleton')]
class DispatchItemRepository extends Repository
{
    /**
     * @return array<DispatchItem>
     */
    public function findQueued(NewsletterDispatch $dispatch, int $limit): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('dispatch', $dispatch),
                $query->equals('status', DispatchItem::STATUS_QUEUED)
            ))
            ->setLimit($limit)
            ->execute()
            ->toArray();
    }

    /**
     * @return array<DispatchItem>
     */
    public function findFailed(NewsletterDispatch $dispatch): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('dispatch', $dispatch),
                $query->equals('status', DispatchItem::STATUS_FAILED)
            ))
            ->execute()
            ->toArray();
    }

    /**
     * The queue rows of one recipient. They reference the subscriber through
     * a foreign key, so they have to go before the subscriber can be deleted.
     *
     * @return array<DispatchItem>
     */
    public function findBySubscriber(Subscriber $subscriber): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->equals('subscriber', $subscriber))
            ->execute()
            ->toArray();
    }

    /**
     * Mails sent since then, over all send-outs.
     */
    public function countSentSince(\DateTimeInterface $since): int
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('status', DispatchItem::STATUS_SENT),
                $query->greaterThanOrEqual('sentAt', $since)
            ))
            ->count();
    }

    public function countByStatus(NewsletterDispatch $dispatch, string $status): int
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('dispatch', $dispatch),
                $query->equals('status', $status)
            ))
            ->count();
    }
}
