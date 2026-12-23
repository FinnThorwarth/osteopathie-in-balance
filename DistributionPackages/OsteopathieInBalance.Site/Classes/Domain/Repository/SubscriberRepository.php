<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Repository;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\QueryInterface;
use Neos\Flow\Persistence\QueryResultInterface;
use Neos\Flow\Persistence\Repository;
use OsteopathieInBalance\Site\Domain\Model\ListMembership;
use OsteopathieInBalance\Site\Domain\Model\NewsletterList;
use OsteopathieInBalance\Site\Domain\Model\Subscriber;

/**
 * @method Subscriber|null findOneByEmail(string $email)
 */
#[Flow\Scope('singleton')]
class SubscriberRepository extends Repository
{
    /**
     * @var array<string, string>
     */
    protected $defaultOrderings = ['createdAt' => QueryInterface::ORDER_DESCENDING];

    /**
     * The backend module's list: optionally one status, optionally a search
     * term matched against address and name, optionally one recipient list
     * (active or waiting for confirmation there). Newest first.
     *
     * @return QueryResultInterface<Subscriber>
     */
    public function findFiltered(?string $status, ?string $searchTerm, ?NewsletterList $list = null): QueryResultInterface
    {
        $query = $this->createQuery();
        $constraints = [];

        if ($list !== null) {
            $constraints[] = $this->onListConstraint($query, $list);
        }
        if ($status !== null && $status !== '') {
            $constraints[] = $query->equals('status', $status);
        }
        if ($searchTerm !== null && trim($searchTerm) !== '') {
            $like = '%' . trim($searchTerm) . '%';
            $constraints[] = $query->logicalOr(
                $query->like('email', $like, false),
                $query->like('name', $like, false)
            );
        }

        if ($constraints !== []) {
            $query->matching($query->logicalAnd(...$constraints));
        }

        return $query->execute();
    }

    /**
     * The recipients of a newsletter for this list.
     *
     * @return array<Subscriber>
     */
    public function findReceiving(NewsletterList $list): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('status', Subscriber::STATUS_CONFIRMED),
                $query->equals('memberships.newsletterList', $list),
                $query->equals('memberships.status', ListMembership::STATUS_ACTIVE)
            ))
            ->execute()
            ->toArray();
    }

    public function countByStatus(string $status, ?NewsletterList $list = null): int
    {
        $query = $this->createQuery();
        $constraint = $query->equals('status', $status);
        if ($list !== null) {
            $constraint = $query->logicalAnd($constraint, $this->onListConstraint($query, $list));
        }

        return $query->matching($constraint)->count();
    }

    /**
     * On the list, or waiting for the confirmation of it — not left. Both
     * conditions go through the same join of `memberships`, so they apply to
     * one and the same membership row.
     */
    private function onListConstraint(QueryInterface $query, NewsletterList $list): object
    {
        return $query->logicalAnd(
            $query->equals('memberships.newsletterList', $list),
            $query->logicalNot($query->equals('memberships.status', ListMembership::STATUS_UNSUBSCRIBED))
        );
    }

    /**
     * Unsubscribed addresses kept only as proof of the former consent.
     * Deleted once that proof can no longer be needed.
     *
     * @return array<Subscriber>
     */
    public function findStaleUnsubscribed(\DateTimeInterface $before): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('status', Subscriber::STATUS_UNSUBSCRIBED),
                $query->lessThan('unsubscribedAt', $before)
            ))
            ->execute()
            ->toArray();
    }

    /**
     * Opt-ins that were never confirmed. Deleted after a grace period so the
     * table does not turn into a graveyard of addresses nobody consented with.
     *
     * @return array<Subscriber>
     */
    public function findStalePending(\DateTimeInterface $before): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalAnd(
                $query->equals('status', Subscriber::STATUS_PENDING),
                $query->lessThan('createdAt', $before)
            ))
            ->execute()
            ->toArray();
    }
}
