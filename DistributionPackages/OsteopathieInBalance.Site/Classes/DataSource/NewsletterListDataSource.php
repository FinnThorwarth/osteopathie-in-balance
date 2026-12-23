<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\DataSource;

use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\Flow\Annotations as Flow;
use Neos\Neos\Service\DataSource\AbstractDataSource;
use OsteopathieInBalance\Site\Domain\Service\NewsletterListService;

/**
 * The recipient lists for the inspector's "Empfängerliste" select boxes.
 *
 * The value is the list's identifier, which never changes; the default list
 * is not offered, because an empty field already means it — so the choice
 * keeps meaning "the default list" when another list becomes the default.
 * `openForSignup: true` (the sign-up form) leaves out the lists that only
 * the editor fills.
 */
class NewsletterListDataSource extends AbstractDataSource
{
    /**
     * @var string
     */
    protected static $identifier = 'oib-newsletter-lists';

    #[Flow\Inject]
    protected NewsletterListService $listService;

    /**
     * @param array<mixed> $arguments
     * @return list<array{value: string, label: string}>
     */
    public function getData(?Node $node = null, array $arguments = []): array
    {
        $onlyOpen = filter_var($arguments['openForSignup'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $options = [];
        foreach ($this->listService->allLists() as $list) {
            // A list chosen before it became the default stays selectable,
            // or the select box would show the stored value without a label
            $chosen = $node?->getProperty('recipientList') === $list->getIdentifier();
            if (!$chosen && ($list->isDefault() || ($onlyOpen && !$list->isOpenForSignup()))) {
                continue;
            }
            $options[] = ['value' => $list->getIdentifier(), 'label' => $list->getName()];
        }

        return $options;
    }
}
