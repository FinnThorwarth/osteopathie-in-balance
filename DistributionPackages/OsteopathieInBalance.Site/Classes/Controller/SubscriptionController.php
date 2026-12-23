<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Controller;

use GuzzleHttp\Psr7\Response;
use Neos\ContentRepositoryRegistry\ContentRepositoryRegistry;
use Neos\ContentRepository\Core\DimensionSpace\DimensionSpacePoint;
use Neos\ContentRepository\Core\Projection\ContentGraph\Node;
use Neos\ContentRepository\Core\SharedModel\Workspace\WorkspaceName;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Mvc\Controller\ActionController;
use Neos\Neos\Domain\Repository\SiteRepository;
use Neos\Neos\Domain\Service\NodeTypeNameFactory;
use Neos\Neos\Domain\SubtreeTagging\NeosVisibilityConstraints;
use OsteopathieInBalance\Site\Domain\Service\MailRenderer;
use OsteopathieInBalance\Site\Domain\Service\MailService;
use OsteopathieInBalance\Site\Domain\Service\NewsletterListService;
use OsteopathieInBalance\Site\Domain\Service\NewsletterService;
use OsteopathieInBalance\Site\Domain\Service\SubscriptionService;
use OsteopathieInBalance\Site\View\MessageFusionView;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Newsletter sign-up, confirmation and unsubscribe.
 *
 * The answer pages are rendered through Fusion for the site node — the
 * `newsletterMessage` path in Root.fusion — so they carry the site's header
 * and footer like every other page (the earlier Fluid layout stood alone).
 */
class SubscriptionController extends ActionController
{
    #[Flow\Inject]
    protected \Psr\Log\LoggerInterface $systemLogger;

    protected $defaultViewObjectName = MessageFusionView::class;

    #[Flow\Inject]
    protected SubscriptionService $subscriptionService;

    #[Flow\Inject]
    protected SiteRepository $siteRepository;

    #[Flow\Inject]
    protected ContentRepositoryRegistry $contentRepositoryRegistry;

    #[Flow\Inject]
    protected MailRenderer $mailRenderer;

    #[Flow\Inject]
    protected MailService $mailService;

    #[Flow\Inject]
    protected NewsletterService $newsletterService;

    #[Flow\Inject]
    protected NewsletterListService $listService;

    #[Flow\InjectConfiguration(path: 'newsletter', package: 'OsteopathieInBalance.Site')]
    protected array $newsletterSettings;

    public function subscribeAction(string $email = '', string $name = '', string $datenschutz = '', string $webseite = '', string $list = ''): ResponseInterface
    {
        $email = trim($email);
        $name = trim($name);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || mb_strlen($name) > 100 || preg_match('/[\r\n]/', $name)) {
            return $this->renderPage('Angaben prüfen', 'Bitte prüfen Sie Ihre E-Mail-Adresse und Ihren Namen und versuchen Sie es erneut.');
        }
        if ($datenschutz !== '1') {
            return $this->renderPage('Zustimmung fehlt', 'Bitte stimmen Sie der Anmeldung im Formular zu.');
        }
        $target = $list === '' ? $this->listService->defaultList() : $this->listService->findByIdentifier($list);
        if (!$target?->isOpenForSignup()) {
            return $this->renderPage('Anmeldung nicht möglich', 'Für diese Liste ist keine Anmeldung über die Website möglich.');
        }

        // Honeypot and already subscribed addresses receive the same response.
        $membership = $webseite === '' ? $this->subscriptionService->subscribe($email, $name, $this->clientIp(), $target) : null;
        if ($membership !== null) {
            $html = $this->mailRenderer->render('doubleOptIn', [
                'confirmationUri' => $this->newsletterService->baseUri() . 'newsletter/bestaetigen/' . $membership->getConfirmationToken(),
                'listName' => $target->getName(),
                'days' => $this->newsletterSettings['pendingLifetimeDays'],
            ]);
            try {
                $this->mailService->send(
                    $email, null, 'Bitte bestätigen Sie Ihre Newsletter-Anmeldung', $html, $this->mailService->htmlToPlaintext($html)
                );
            } catch (TransportExceptionInterface $exception) {
                $this->systemLogger->error('Versand der Newsletter-Bestätigung fehlgeschlagen.', ['code' => $exception->getCode()]);
                return $this->renderPage('Versand nicht möglich', 'Ihre Anmeldung ist noch offen. Bitte versuchen Sie es in fünf Minuten erneut.');
            }
        }

        return $this->renderPage('Bitte prüfen Sie Ihr Postfach', 'Bei einer neuen Anmeldung erhalten Sie eine E-Mail. Bestätigen Sie Ihre Anmeldung mit einem Klick auf den Link darin. Erst dann erhalten Sie den Newsletter.');
    }

    // One click in the mail is enough: the page submits itself. Consent still changes
    // only on POST, because mail scanners prefetch links. The button is the no-JS fallback.
    public function confirmAction(string $token): ResponseInterface
    {
        $membership = $this->subscriptionService->pending($token);
        if ($membership === null) {
            return $this->renderPage('Link nicht mehr gültig', 'Dieser Link wurde schon verwendet oder ist abgelaufen. Wenn Sie Ihre Anmeldung bereits bestätigt haben, ist nichts weiter zu tun. Sonst können Sie sich erneut anmelden.');
        }
        $list = $membership->getNewsletterList()->getName();
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return $this->renderPage('Anmeldung bestätigen', 'Möchten Sie den Newsletter ' . ($list === 'Newsletter' ? '' : '„' . $list . '“ ') . 'von Osteopathie in Balance erhalten?', 'Ja, Newsletter abonnieren', true);
        }
        $this->subscriptionService->confirm($membership, $this->clientIp());

        return $this->renderPage('Anmeldung bestätigt', 'Vielen Dank! Sie sind für „' . $list . '“ angemeldet. In jeder Ausgabe finden Sie einen Link zur Abmeldung.');
    }

    public function unsubscribeAction(string $token): ResponseInterface
    {
        $membership = $this->subscriptionService->active($token);
        if ($membership === null) {
            return $this->renderPage('Link nicht mehr gültig', 'Dieser Abmeldelink ist ungültig oder die Abmeldung ist bereits erfolgt.');
        }
        $list = $membership->getNewsletterList()->getName();
        if ($this->request->getHttpRequest()->getMethod() !== 'POST') {
            return $this->renderPage('Newsletter abmelden', 'Möchten Sie sich von „' . $list . '“ abmelden? Andere Abonnements bleiben bestehen.', 'Jetzt abmelden');
        }
        $this->subscriptionService->unsubscribe($membership);

        return $this->renderPage('Abmeldung bestätigt', 'Sie sind von „' . $list . '“ abgemeldet. Vielen Dank für Ihr Interesse.');
    }

    private function clientIp(): ?string
    {
        $server = $this->request->getHttpRequest()->getServerParams();

        return $server['REMOTE_ADDR'] ?? null;
    }

    /**
     * Neos.Neos:Page is an Http.Message, so Fusion hands back a full response
     * — Flow passes a ResponseInterface returned by an action straight through.
     */
    private function renderPage(string $headline, string $message, string $button = '', bool $autoSubmit = false): ResponseInterface
    {
        $this->view->setFusionPath('newsletterMessage');
        // Nothing here is cacheable: the page differs per outcome, not per node
        $this->view->setOption('enableContentCache', false);
        $this->view->assignMultiple([
            // Fusion globals: Neos.Neos:NodeUri in header and footer needs the request
            'request' => $this->request,
            'value' => $this->siteNode(),
            'headline' => $headline,
            'message' => $message,
            'button' => $button,
            'autoSubmit' => $autoSubmit,
            'newsletterResponse' => true,
        ]);

        $rendered = $this->view->render();

        $response = $rendered instanceof ResponseInterface
            ? $rendered
            : new Response(200, ['Content-Type' => 'text/html; charset=UTF-8'], $rendered);

        return $response->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    /**
     * The site node of the live workspace — the page the message is rendered
     * "for", which gives Fusion its site, header and footer.
     */
    private function siteNode(): Node
    {
        $site = $this->siteRepository->findDefault();
        if ($site === null) {
            throw new \RuntimeException('No site configured.', 1758200001);
        }

        $contentGraph = $this->contentRepositoryRegistry
            ->get($site->getConfiguration()->contentRepositoryId)
            ->getContentGraph(WorkspaceName::forLive());
        $sitesRoot = $contentGraph->findRootNodeAggregateByType(NodeTypeNameFactory::forSites());
        $siteNode = $sitesRoot === null ? null : $contentGraph
            ->getSubgraph(DimensionSpacePoint::fromArray(['language' => 'de']), NeosVisibilityConstraints::excludeRemoved()->merge(NeosVisibilityConstraints::excludeDisabled()))
            ->findNodeByPath($site->getNodeName()->toNodeName(), $sitesRoot->nodeAggregateId);
        if ($siteNode === null) {
            throw new \RuntimeException('Site node not found in the live workspace.', 1758200002);
        }

        return $siteNode;
    }
}
