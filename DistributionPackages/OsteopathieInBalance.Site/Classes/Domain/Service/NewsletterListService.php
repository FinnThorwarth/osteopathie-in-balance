<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Service;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use OsteopathieInBalance\Site\Domain\Model\NewsletterDispatch;
use OsteopathieInBalance\Site\Domain\Model\NewsletterList;
use OsteopathieInBalance\Site\Domain\Repository\ListMembershipRepository;
use OsteopathieInBalance\Site\Domain\Repository\NewsletterDispatchRepository;
use OsteopathieInBalance\Site\Domain\Repository\NewsletterListRepository;

/**
 * Recipient lists: the default list, resolving the identifiers that
 * documents and forms store, creating and deleting lists.
 */
#[Flow\Scope('singleton')]
class NewsletterListService
{
    public const DEFAULT_IDENTIFIER = 'newsletter';

    #[Flow\Inject]
    protected NewsletterListRepository $listRepository;

    #[Flow\Inject]
    protected ListMembershipRepository $membershipRepository;

    #[Flow\Inject]
    protected NewsletterDispatchRepository $dispatchRepository;

    #[Flow\Inject]
    protected PersistenceManagerInterface $persistenceManager;

    /**
     * The general newsletter. The migration creates it; should it be missing
     * all the same (a database set up without the migration's data step), it
     * is created here, so nothing that relies on it ever gets null.
     */
    public function defaultList(): NewsletterList
    {
        $list = $this->listRepository->findDefault();
        if ($list !== null) {
            return $list;
        }

        $list = $this->listRepository->findOneByIdentifier(self::DEFAULT_IDENTIFIER);
        if ($list === null) {
            $list = new NewsletterList(self::DEFAULT_IDENTIFIER, 'Newsletter', null, true);
            $list->setIsDefault(true);
            $this->listRepository->add($list);
        } else {
            $list->setIsDefault(true);
            $this->listRepository->update($list);
        }
        $this->persistenceManager->persistAll();

        return $list;
    }

    /**
     * @return array<NewsletterList> the default list first, then by name
     */
    public function allLists(): array
    {
        $this->defaultList();

        return $this->listRepository->findAllOrdered();
    }

    /**
     * Only with more than the default list does the module show lists at
     * all — otherwise it looks as it did before they existed.
     */
    public function hasSeveralLists(): bool
    {
        return $this->listRepository->countAll() > 1;
    }

    public function findByIdentifier(string $identifier): ?NewsletterList
    {
        return $identifier === '' ? null : $this->listRepository->findOneByIdentifier($identifier);
    }

    /**
     * What a stored identifier stands for: empty means the default list.
     *
     * @throws \RuntimeException if the identifier names a list that is gone —
     *                           falling back to the default list would send a
     *                           group's mail to everybody
     */
    public function resolve(?string $identifier): NewsletterList
    {
        if ($identifier === null || trim($identifier) === '') {
            return $this->defaultList();
        }

        return $this->findByIdentifier(trim($identifier)) ?? throw new \RuntimeException(sprintf(
            'Die Empfängerliste „%s“ gibt es nicht (mehr). Bitte wählen Sie im Inspector eine andere.',
            $identifier
        ), 1764150001);
    }

    /**
     * @param array<string> $identifiers
     * @return array<NewsletterList>
     */
    public function resolveMany(array $identifiers): array
    {
        $lists = [];
        foreach ($identifiers as $identifier) {
            $list = $this->findByIdentifier((string)$identifier);
            if ($list !== null) {
                $lists[$list->getIdentifier()] = $list;
            }
        }

        return array_values($lists);
    }

    public function create(string $name, ?string $description, bool $openForSignup): NewsletterList
    {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException('Die Liste braucht einen Namen.', 1764150002);
        }

        $list = new NewsletterList($this->uniqueIdentifier($name), $name, $description, $openForSignup);
        $this->listRepository->add($list);
        $this->persistenceManager->persistAll();

        return $list;
    }

    public function makeDefault(NewsletterList $list): void
    {
        foreach ($this->listRepository->findAll() as $other) {
            if ($other !== $list && $other->isDefault()) {
                $other->setIsDefault(false);
                $this->listRepository->update($other);
            }
        }
        $list->setIsDefault(true);
        $this->listRepository->update($list);
        $this->persistenceManager->persistAll();
    }

    /**
     * Delete a list with all its memberships. Earlier send-outs keep the
     * list's name; the reference to it is cleared.
     *
     * @throws \RuntimeException for the default list, and while a send-out
     *                           to the list is still running
     */
    public function delete(NewsletterList $list): void
    {
        if ($list->isDefault()) {
            throw new \RuntimeException('Die Standardliste lässt sich nicht löschen. Machen Sie vorher eine andere Liste zur Standardliste.', 1764150003);
        }

        $dispatches = $this->dispatchRepository->findByNewsletterList($list);
        foreach ($dispatches as $dispatch) {
            if ($dispatch->getStatus() !== NewsletterDispatch::STATUS_FINISHED) {
                throw new \RuntimeException(sprintf(
                    'An diese Liste läuft gerade ein Versand („%s“). Löschen Sie sie, wenn er abgeschlossen ist.',
                    $dispatch->getSubject()
                ), 1764150004);
            }
        }

        foreach ($dispatches as $dispatch) {
            $dispatch->detachList();
            $this->dispatchRepository->update($dispatch);
        }
        foreach ($this->membershipRepository->findByNewsletterList($list) as $membership) {
            $membership->getSubscriber()->getMemberships()->removeElement($membership);
            $this->membershipRepository->remove($membership);
        }
        $this->listRepository->remove($list);
        $this->persistenceManager->persistAll();
    }

    /**
     * `Ausbildung 2027` → `ausbildung-2027`; `-2`, `-3` … if taken. Never
     * changes afterwards, so renaming a list keeps documents and links intact.
     */
    private function uniqueIdentifier(string $name): string
    {
        $slug = strtr(mb_strtolower($name), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', $slug), '-');
        $slug = substr($slug !== '' ? $slug : 'liste', 0, 56);

        $candidate = $slug;
        for ($i = 2; $this->listRepository->findOneByIdentifier($candidate) !== null; $i++) {
            $candidate = $slug . '-' . $i;
        }

        return $candidate;
    }
}
