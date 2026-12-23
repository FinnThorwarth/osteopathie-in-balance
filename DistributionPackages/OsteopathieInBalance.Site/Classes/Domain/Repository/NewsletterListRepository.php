<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Repository;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\QueryInterface;
use Neos\Flow\Persistence\Repository;
use OsteopathieInBalance\Site\Domain\Model\NewsletterList;

/**
 * @method NewsletterList|null findOneByIdentifier(string $identifier)
 */
#[Flow\Scope('singleton')]
class NewsletterListRepository extends Repository
{
    /**
     * The default list first, then by name.
     *
     * @var array<string, string>
     */
    protected $defaultOrderings = [
        'isDefault' => QueryInterface::ORDER_DESCENDING,
        'name' => QueryInterface::ORDER_ASCENDING,
    ];

    public function findDefault(): ?NewsletterList
    {
        $query = $this->createQuery();

        $list = $query->matching($query->equals('isDefault', true))->execute()->getFirst();

        return $list instanceof NewsletterList ? $list : null;
    }

    /**
     * @return array<NewsletterList>
     */
    public function findAllOrdered(): array
    {
        return $this->findAll()->toArray();
    }
}
