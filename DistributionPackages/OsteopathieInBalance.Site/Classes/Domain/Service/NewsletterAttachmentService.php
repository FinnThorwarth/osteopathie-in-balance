<?php

declare(strict_types=1);

namespace OsteopathieInBalance\Site\Domain\Service;

use Neos\Flow\Annotations as Flow;
use Neos\Flow\Persistence\PersistenceManagerInterface;
use Neos\Flow\ResourceManagement\PersistentResource;
use Neos\Flow\ResourceManagement\ResourceManager;

/**
 * Files attached to a newsletter.
 *
 * A send-out runs in several batches. It therefore keeps its own resource
 * objects: Flow only removes a stored file once no resource refers to it, so
 * replacing or deleting the asset in between does not change the mails.
 */
#[Flow\Scope('singleton')]
class NewsletterAttachmentService
{
    #[Flow\Inject]
    protected ResourceManager $resourceManager;

    #[Flow\Inject]
    protected PersistenceManagerInterface $persistenceManager;

    /**
     * @param list<PersistentResource> $resources
     * @return list<array{name: string, type: string, content: string}>
     */
    public function read(array $resources): array
    {
        return array_map(static function (PersistentResource $resource): array {
            $stream = $resource->getStream();
            $content = is_resource($stream) ? stream_get_contents($stream) : false;
            if ($content === false) {
                throw new \RuntimeException(sprintf('Der Anhang „%s“ lässt sich nicht lesen.', $resource->getFilename()), 1766500002);
            }
            fclose($stream);

            return ['name' => $resource->getFilename(), 'type' => $resource->getMediaType(), 'content' => $content];
        }, $resources);
    }

    /**
     * @param list<PersistentResource> $resources
     * @return list<string> Identifiers of the copies
     */
    public function copy(array $resources): array
    {
        return array_map(function (PersistentResource $resource): string {
            $copy = $this->resourceManager->importResource($resource->getStream(), $resource->getCollectionName());
            $copy->setFilename($resource->getFilename());

            return (string)$this->persistenceManager->getIdentifierByObject($copy);
        }, $resources);
    }

    /**
     * @param array<string> $identifiers
     * @return list<array{name: string, type: string, content: string}>
     */
    public function readCopies(array $identifiers): array
    {
        return $this->read(array_map(function (string $identifier): PersistentResource {
            return $this->find($identifier)
                ?? throw new \RuntimeException('Ein Anhang ist nicht mehr vorhanden.', 1766500003);
        }, array_values($identifiers)));
    }

    /**
     * @param array<string> $identifiers
     */
    public function deleteCopies(array $identifiers): void
    {
        foreach ($identifiers as $identifier) {
            $resource = $this->find($identifier);
            if ($resource !== null) {
                $this->resourceManager->deleteResource($resource);
            }
        }
    }

    private function find(string $identifier): ?PersistentResource
    {
        return $this->persistenceManager->getObjectByIdentifier($identifier, PersistentResource::class);
    }
}
