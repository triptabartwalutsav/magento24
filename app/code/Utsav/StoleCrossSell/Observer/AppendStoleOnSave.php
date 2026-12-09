<?php
declare(strict_types=1);

namespace Utsav\StoleCrossSell\Observer;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use Utsav\StoleCrossSell\Model\Sync;

/**
 * On product save, append the color-matched stole to the product's cross-sells.
 * Never blocks the save: errors are only logged.
 */
class AppendStoleOnSave implements ObserverInterface
{
    private Sync $sync;
    private LoggerInterface $logger;

    public function __construct(Sync $sync, LoggerInterface $logger)
    {
        $this->sync = $sync;
        $this->logger = $logger;
    }

    public function execute(Observer $observer): void
    {
        $product = $observer->getEvent()->getProduct();
        if (!$product instanceof Product || !$this->sync->isEnabled()) {
            return;
        }
        if ((int)$product->getVisibility() === Visibility::VISIBILITY_NOT_VISIBLE) {
            return; // child simples are not shown on their own, so they have no FBT section
        }
        try {
            $this->sync->process($product);
        } catch (\Throwable $e) {
            $this->logger->error(
                'Utsav_StoleCrossSell: could not append stole for SKU ' . $product->getSku() . ': ' . $e->getMessage()
            );
        }
    }
}
