<?php

/**
 * @author Mygento Team
 * @copyright 2026 Mygento (https://www.mygento.com)
 * @package Mygento_IndexNow
 */

declare(strict_types=1);

namespace Mygento\IndexNow\Observer;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use Mygento\IndexNow\Model\Config;
use Mygento\IndexNow\Model\Service\IndexNowSender;
use Psr\Log\LoggerInterface;

class ProductSaveAfter implements ObserverInterface
{
    public function __construct(
        private UrlFinderInterface $urlFinder,
        private StoreManagerInterface $storeManager,
        private IndexNowSender $indexNowSender,
        private LoggerInterface $logger,
        private Config $config,
    ) {}

    public function execute(Observer $observer): void
    {
        $product = $observer->getEvent()->getProduct();

        if (!$this->shouldProcess($product)) {
            return;
        }

        try {
            $urlList = $this->buildUrlList($product);
            $this->indexNowSender->submitUrl($urlList);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                '[IndexNow] Error generating/sending the URL for product %s: %s',
                (string) $product->getId(),
                $e->getMessage(),
            ));
        }
    }

    private function shouldProcess(mixed $product): bool
    {
        return $this->config->isEnabled()
            && $product instanceof ProductInterface
            && (bool) $product->getId()
            && $this->isSendingNeeded($product);
    }

    /**
     * @return int[]
     */
    private function getStoreIds(ProductInterface $product): array
    {
        $storeIds = $product->getStoreIds();

        if (empty($storeIds)) {
            return array_map(
                static fn($store): int => (int) $store->getId(),
                $this->storeManager->getStores(),
            );
        }

        return array_map('intval', $storeIds);
    }

    /**
     * @return string[]
     */
    private function buildUrlList(ProductInterface $product): array
    {
        $urlList = [];

        foreach ($this->getStoreIds($product) as $storeId) {
            $url = $this->getProductUrl($product, $storeId);

            if ($url !== null) {
                $urlList[] = $url;
            }
        }

        return $urlList;
    }

    private function getProductUrl(ProductInterface $product, int $storeId): ?string
    {
        $rewrite = $this->urlFinder->findOneByData([
            UrlRewrite::ENTITY_ID => $product->getId(),
            UrlRewrite::ENTITY_TYPE => 'product',
            UrlRewrite::STORE_ID => $storeId,
        ]);

        if (!$rewrite || !$rewrite->getRequestPath()) {
            return null;
        }

        $baseUrl = rtrim(
            $this->storeManager->getStore($storeId)->getBaseUrl(),
            '/',
        );

        $requestPath = ltrim((string) $rewrite->getRequestPath(), '/');

        return $baseUrl . '/' . $requestPath;
    }

    private function isSendingNeeded(ProductInterface $product): bool
    {
        if (!$this->config->isEnabledForAttributes()) {
            return true;
        }

        $productAttributes = $this->config->getProductAttributes();

        if (empty($productAttributes)) {
            return false;
        }

        $originalData = $product->getOrigData();

        foreach ($productAttributes as $attributeCode) {
            $originalValue = $originalData[$attributeCode] ?? null;

            if ($product->getData($attributeCode) !== $originalValue) {
                return true;
            }
        }

        return false;
    }
}
