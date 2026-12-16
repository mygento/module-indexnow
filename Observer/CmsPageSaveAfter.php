<?php

/**
 * @author Mygento Team
 * @copyright 2026 Mygento (https://www.mygento.com)
 * @package Mygento_IndexNow
 */

declare(strict_types=1);

namespace Mygento\IndexNow\Observer;

use Magento\Cms\Model\Page;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Mygento\IndexNow\Model\Config;
use Mygento\IndexNow\Model\Service\IndexNowSender;
use Psr\Log\LoggerInterface;

class CmsPageSaveAfter implements ObserverInterface
{
    public function __construct(
        private StoreManagerInterface $storeManager,
        private ScopeConfigInterface $scopeConfig,
        private IndexNowSender $indexNowSender,
        private Config $config,
        private LoggerInterface $logger,
    ) {}

    public function execute(Observer $observer): void
    {
        $page = $observer->getEvent()->getObject();

        if (!$this->shouldProcess($page)) {
            return;
        }

        try {
            $urlList = $this->buildUrlList($page);
            $this->indexNowSender->submitUrl($urlList);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                '[IndexNow] Error sending CMS page %s: %s',
                (string) $page->getId(),
                $e->getMessage(),
            ));
        }
    }

    private function shouldProcess(mixed $page): bool
    {
        return $this->config->isEnabled()
            && $page instanceof Page
            && (bool) $page->getPageId()
            && (bool) $page->getIdentifier();
    }

    /**
     * @return int[]
     */
    private function getStoreIds(Page $page): array
    {
        $storeIds = $page->getStoreId();

        if ($storeIds === null || in_array(Store::DEFAULT_STORE_ID, (array) $storeIds)) {
            return array_map(
                static fn($store): int => (int) $store->getId(),
                $this->storeManager->getStores(),
            );
        }

        return array_map('intval', (array) $storeIds);
    }

    /**
     * @return string[]
     */
    private function buildUrlList(Page $page): array
    {
        $urlList = [];
        $identifier = $page->getIdentifier();

        foreach ($this->getStoreIds($page) as $storeId) {
            $urlList[] = $this->buildPageUrl($identifier, $storeId);
        }

        return $urlList;
    }

    private function buildPageUrl(string $identifier, int $storeId): string
    {
        $baseUrl = rtrim(
            $this->storeManager->getStore($storeId)->getBaseUrl(),
            '/',
        );

        if ($identifier === 'home') {
            return $baseUrl . '/';
        }

        $suffix = (string) $this->scopeConfig->getValue(
            'cms/page/url_suffix',
            ScopeInterface::SCOPE_STORE,
            $storeId,
        );

        return $baseUrl . '/' . ltrim($identifier, '/') . $suffix;
    }
}
