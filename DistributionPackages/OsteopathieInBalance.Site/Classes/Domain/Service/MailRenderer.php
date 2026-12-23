<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Service;

use Neos\Flow\Annotations as Flow;
use Neos\Fusion\View\FusionView;

/**
 * Renders mail bodies from Fusion without a document node.
 *
 * Both the confirmation mails and the newsletter dispatch need the CI mail
 * layout, but neither runs inside a page rendering — the CLI has no request at
 * all. A standalone FusionView over Resources/Private/FusionMail keeps a single
 * source of truth for the design.
 */
#[Flow\Scope('singleton')]
class MailRenderer
{
    /**
     * @param array<string, mixed> $variables
     */
    public function render(string $fusionPath, array $variables = []): string
    {
        $view = new FusionView();
        // The framework prototypes (Neos.Fusion:Component, AFX helpers) are not
        // auto-included in a standalone view, so their path comes first.
        $view->setFusionPathPatterns([
            'resource://Neos.Fusion/Private/Fusion',
            'resource://OsteopathieInBalance.Site/Private/FusionMail',
        ]);
        $view->setFusionPath($fusionPath);
        $view->assignMultiple($variables);

        return (string)$view->render();
    }
}
