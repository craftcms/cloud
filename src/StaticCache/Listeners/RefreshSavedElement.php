<?php

declare(strict_types=1);

namespace CraftCms\Cloud\StaticCache\Listeners;

use CraftCms\Cloud\StaticCache\CloudProxyClient;
use CraftCms\Cms\Element\ElementHelper;
use CraftCms\Cms\Element\Events\ElementSaved;
use CraftCms\HttpCache\HttpCacheManager;

/**
 * Purges a saved element's page by URL and has the gateway fetch it again, so the next visitor gets a cached page.
 *
 * craftcms/http-cache already purges the element's tags. Elements without a URI, such as assets, have no page.
 */
readonly class RefreshSavedElement
{
    public function __construct(
        private HttpCacheManager $httpCache,
    ) {}

    public function handle(ElementSaved $event): void
    {
        $element = $event->element;

        if ($element->uri === null || ElementHelper::isDraftOrRevision($element)) {
            return;
        }

        $url = $element->getUrl();

        if ($url !== null) {
            $this->httpCache->invalidator(CloudProxyClient::NAME)->refreshPath($url);
        }
    }
}
