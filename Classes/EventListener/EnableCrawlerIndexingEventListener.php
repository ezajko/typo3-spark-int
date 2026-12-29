<?php

declare(strict_types=1);

namespace RootBa\SparkInt\EventListener;

use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\IndexedSearch\Event\EnableIndexingEvent;

/**
 * Enables indexed_search indexing for crawler requests that force re-indexing.
 */
#[AsEventListener('spark-int/enable-crawler-indexing')]
final readonly class EnableCrawlerIndexingEventListener
{
    public function __invoke(EnableIndexingEvent $event): void
    {
        $crawler = $event->getRequest()->getAttribute('tx_crawler');
        if (is_array($crawler) && ($crawler['forceIndexing'] ?? false) === true) {
            $event->enableIndexing();
        }
    }
}
