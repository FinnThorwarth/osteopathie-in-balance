<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Repository;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\Repository;
use OsteopathieInBalance\Site\Domain\Model\NewsletterDispatch;
use OsteopathieInBalance\Site\Domain\Model\NewsletterList;

/**
 * @method NewsletterDispatch|null findOneByNodeAggregateId(string $nodeAggregateId)
 */
#[Flow\Scope('singleton')]
class NewsletterDispatchRepository extends Repository
{
    /**
     * @var array<string, string>
     */
    protected $defaultOrderings = ['createdAt' => \Neos\Flow\Persistence\QueryInterface::ORDER_DESCENDING];

    /**
     * @return array<NewsletterDispatch>
     */
    public function findUnfinished(): array
    {
        $query = $this->createQuery();

        return $query
            ->matching($query->logicalOr(
                $query->equals('status', NewsletterDispatch::STATUS_PREPARED),
                $query->equals('status', NewsletterDispatch::STATUS_SENDING)
            ))
            ->execute()
            ->toArray();
    }

    /**
     * @return array<NewsletterDispatch>
     */
    public function findByNewsletterList(NewsletterList $list): array
    {
        $query = $this->createQuery();

        return $query->matching($query->equals('newsletterList', $list))->execute()->toArray();
    }
}
