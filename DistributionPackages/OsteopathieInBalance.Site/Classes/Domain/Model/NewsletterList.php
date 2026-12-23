<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Model;

use Doctrine\ORM\Mapping as ORM;
use Neos\Flow\Annotations as Flow;

/**
 * A recipient list ("Empfängerliste").
 *
 * There is always one default list — the general newsletter, the one the
 * site-wide sign-up and every newsletter without an explicit choice use.
 * Further lists are optional (a seminar group, a training cohort); with only
 * the default list the module behaves as before lists existed.
 *
 * The `identifier` is the stable handle: it is what a newsletter document and
 * a sign-up form store and what the unsubscribe link carries, so renaming a
 * list never breaks either.
 *
 * @Flow\Entity
 * @ORM\Table(name="oib_newsletter_newsletterlist")
 */
class NewsletterList
{
    /**
     * @var string
     * @Flow\Identity
     * @ORM\Column(length=64, unique=true)
     */
    protected $identifier;

    /**
     * @var string
     */
    protected $name;

    /**
     * @var string
     * @ORM\Column(type="text", nullable=true)
     */
    protected $description;

    /**
     * @var boolean
     */
    protected $isDefault = false;

    /**
     * Whether a sign-up form on the website may put people on this list. A
     * closed list is filled by the editor only — otherwise anybody who
     * guesses the identifier could sign up for a group's mails.
     *
     * @var boolean
     */
    protected $openForSignup = false;

    /**
     * @var \DateTimeImmutable
     */
    protected $createdAt;

    public function __construct(string $identifier, string $name, ?string $description = null, bool $openForSignup = false)
    {
        $this->identifier = $identifier;
        $this->name = trim($name);
        $this->setDescription($description);
        $this->openForSignup = $openForSignup;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = trim($name);
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description !== null && trim($description) !== '' ? trim($description) : null;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function setIsDefault(bool $isDefault): void
    {
        $this->isDefault = $isDefault;
    }

    /**
     * The default list is always open: the site-wide sign-up form uses it.
     */
    public function isOpenForSignup(): bool
    {
        return $this->isDefault || $this->openForSignup;
    }

    public function setOpenForSignup(bool $openForSignup): void
    {
        $this->openForSignup = $openForSignup;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
