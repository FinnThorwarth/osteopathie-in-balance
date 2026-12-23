<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\View;

use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindClosestNodeFilter;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\View\FusionView;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Neos' FusionView renders a node and hands Fusion nothing but node,
 * documentNode and site. The newsletter message pages (sign-up received,
 * confirmed, unsubscribed, errors) are rendered for the site node through the
 * regular page template — header and footer included — and additionally need
 * their headline and message in the Fusion context. Every assigned variable
 * except the node itself is passed along.
 */
class MessageFusionView extends FusionView
{
    public function render(): ResponseInterface|StreamInterface
    {
        $currentNode = $this->getCurrentNode();

        $subgraph = $this->contentRepositoryRegistry->subgraphForNode($currentNode);
        $currentSiteNode = $subgraph->findClosestNode(
            $currentNode->aggregateId,
            FindClosestNodeFilter::create(nodeTypes: NodeTypeNameFactory::NAME_SITE)
        );
        if ($currentSiteNode === null) {
            throw new \RuntimeException('No site node found!', 1758200000);
        }

        $fusionRuntime = $this->getFusionRuntime($currentSiteNode);
        $this->setFallbackRuleFromDimension($currentNode->dimensionSpacePoint);

        $context = $this->variables;
        unset($context['value'], $context['site']);

        return $fusionRuntime->renderEntryPathWithContext($this->fusionPath, array_merge($context, [
            'node' => $currentNode,
            'documentNode' => $currentNode,
            'site' => $currentSiteNode,
        ]));
    }
}
