<?php
declare(strict_types=1);

namespace Utsav\StoleCrossSell\Model;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\EntityManager\MetadataPool;

/**
 * Decides the stole for one product and appends it to its cross-sells (FBT).
 */
class Sync
{
    public const XML_ENABLED = 'utsav_stole_fbt/general/enabled';
    public const XML_COLOR_ATTRIBUTE = 'utsav_stole_fbt/general/color_attribute';

    private Rules $rules;
    private CategoryPaths $categoryPaths;
    private CrossSellWriter $writer;
    private ScopeConfigInterface $config;
    private MetadataPool $metadataPool;
    private ?array $stoleIds = null;

    public function __construct(
        Rules $rules,
        CategoryPaths $categoryPaths,
        CrossSellWriter $writer,
        ScopeConfigInterface $config,
        MetadataPool $metadataPool
    ) {
        $this->rules = $rules;
        $this->categoryPaths = $categoryPaths;
        $this->writer = $writer;
        $this->config = $config;
        $this->metadataPool = $metadataPool;
    }

    public function isEnabled(): bool
    {
        return $this->config->isSetFlag(self::XML_ENABLED);
    }

    public function getColorAttribute(): string
    {
        return trim((string)$this->config->getValue(self::XML_COLOR_ATTRIBUTE)) ?: 'parent_color';
    }

    /** @return array<string, int> stole sku => entity_id (only SKUs that exist) */
    public function getStoleIds(): array
    {
        if ($this->stoleIds === null) {
            $this->stoleIds = $this->writer->getProductIds($this->rules->getStoleSkus());
        }
        return $this->stoleIds;
    }

    /**
     * @param string $mode 'append', 'dry-run' or 'remove'
     * @return array{status: string, stole: string, color: string}
     *   status: added | exists | would-add | removed | absent | stole-missing | skip: <reason>
     */
    public function process(Product $product, string $mode = 'append'): array
    {
        $color = $this->getColor($product);
        $result = ['status' => '', 'stole' => '', 'color' => $color];

        if (in_array((string)$product->getSku(), $this->rules->getStoleSkus(), true)) {
            $result['status'] = 'skip: is a stole';
            return $result;
        }
        $reason = $this->rules->ineligibleReason($this->categoryPaths->getPaths((array)$product->getCategoryIds()));
        if ($reason !== null) {
            $result['status'] = 'skip: ' . $reason;
            return $result;
        }

        $stoleSku = $this->rules->stoleForColor($color);
        $result['stole'] = $stoleSku;
        $stoleId = $this->getStoleIds()[$stoleSku] ?? null;
        if ($stoleId === null) {
            $result['status'] = 'stole-missing';
            return $result;
        }
        $productLinkId = $this->getProductLinkId($product);
        if (!$productLinkId) {
            $result['status'] = 'skip: product not saved';
            return $result;
        }

        if ($mode === 'dry-run') {
            $result['status'] = 'would-add';
        } elseif ($mode === 'remove') {
            $result['status'] = $this->writer->remove($productLinkId, $stoleId);
        } else {
            $result['status'] = $this->writer->append($productLinkId, $stoleId);
        }
        return $result;
    }

    /** Value catalog_product_link.product_id uses for this product (entity_id; row_id on Adobe Commerce) */
    public function getProductLinkId(Product $product): int
    {
        return (int)$product->getData($this->metadataPool->getMetadata(ProductInterface::class)->getLinkField());
    }

    /** @return array<int, string[]> productLinkId => current cross-sell SKUs in position order */
    public function getCrossSellSkus(array $productLinkIds): array
    {
        return $this->writer->getCrossSellSkus($productLinkIds);
    }

    /** Parent color as text. Several values of a multi-select count as Multi. */
    private function getColor(Product $product): string
    {
        $code = $this->getColorAttribute();
        $text = $product->getResource()->getAttribute($code) ? $product->getAttributeText($code) : false;
        if (is_array($text)) {
            $text = count($text) > 1 ? 'Multi' : (string)reset($text);
        }
        if ($text === false || $text === null || $text === '') {
            $text = $product->getData($code);
        }
        return trim((string)$text);
    }
}
