<?php
declare(strict_types=1);

namespace Utsav\StoleCrossSell\Model;

use Magento\Catalog\Model\Product\Link;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;

/**
 * Writes cross-sell links (catalog_product_link, link type 5) directly.
 * The stole is APPENDED: existing cross-sells are never removed or reordered,
 * and the stole goes after them (last position + 1).
 */
class CrossSellWriter
{
    private ResourceConnection $resource;
    private ?int $positionAttributeId = null;

    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    /**
     * @param string[] $skus
     * @return array<string, int> sku => entity_id, for the SKUs that exist
     */
    public function getProductIds(array $skus): array
    {
        if (!$skus) {
            return [];
        }
        $conn = $this->conn();
        $select = $conn->select()
            ->from($this->resource->getTableName('catalog_product_entity'), ['sku', 'entity_id'])
            ->where('sku IN (?)', $skus);
        return array_map('intval', $conn->fetchPairs($select));
    }

    /**
     * Current cross-sell SKUs of the given products, in position order.
     *
     * @param int[] $productLinkIds link field values (entity_id; row_id on Adobe Commerce)
     * @return array<int, string[]> productLinkId => [sku, ...]
     */
    public function getCrossSellSkus(array $productLinkIds): array
    {
        if (!$productLinkIds) {
            return [];
        }
        $conn = $this->conn();
        $select = $conn->select()
            ->from(['l' => $this->resource->getTableName('catalog_product_link')], ['product_id'])
            ->join(['e' => $this->resource->getTableName('catalog_product_entity')],
                'e.entity_id = l.linked_product_id', ['sku'])
            ->joinLeft(['p' => $this->resource->getTableName('catalog_product_link_attribute_int')],
                'p.link_id = l.link_id AND p.product_link_attribute_id = ' . $this->positionAttributeId(), [])
            ->where('l.product_id IN (?)', $productLinkIds)
            ->where('l.link_type_id = ?', Link::LINK_TYPE_CROSSSELL)
            ->order(['l.product_id', 'p.value', 'l.link_id']);
        $result = [];
        foreach ($conn->fetchAll($select) as $row) {
            $result[(int)$row['product_id']][] = (string)$row['sku'];
        }
        return $result;
    }

    /**
     * Append $stoleId to the cross-sells of the product.
     *
     * @param int $productLinkId value of the product's link field (entity_id; row_id on Adobe Commerce)
     * @return string 'added' or 'exists'
     */
    public function append(int $productLinkId, int $stoleId): string
    {
        $conn = $this->conn();
        $linkTable = $this->resource->getTableName('catalog_product_link');
        $posTable = $this->resource->getTableName('catalog_product_link_attribute_int');

        $exists = $conn->fetchOne(
            $conn->select()->from($linkTable, ['link_id'])
                ->where('product_id = ?', $productLinkId)
                ->where('linked_product_id = ?', $stoleId)
                ->where('link_type_id = ?', Link::LINK_TYPE_CROSSSELL)
        );
        if ($exists) {
            return 'exists';
        }

        $maxPosition = $conn->fetchOne(
            $conn->select()->from(['l' => $linkTable], [])
                ->join(
                    ['p' => $posTable],
                    'p.link_id = l.link_id AND p.product_link_attribute_id = ' . $this->positionAttributeId(),
                    ['max' => new \Zend_Db_Expr('MAX(p.value)')]
                )
                ->where('l.product_id = ?', $productLinkId)
                ->where('l.link_type_id = ?', Link::LINK_TYPE_CROSSSELL)
        );

        $conn->beginTransaction();
        try {
            $conn->insert($linkTable, [
                'product_id'        => $productLinkId,
                'linked_product_id' => $stoleId,
                'link_type_id'      => Link::LINK_TYPE_CROSSSELL,
            ]);
            $conn->insertOnDuplicate($posTable, [
                'product_link_attribute_id' => $this->positionAttributeId(),
                'link_id'                   => (int)$conn->lastInsertId($linkTable),
                'value'                     => $maxPosition === null || $maxPosition === false ? 0 : (int)$maxPosition + 1,
            ], ['value']);
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
        return 'added';
    }

    /**
     * Remove the stole from the product's cross-sells (used by --remove only).
     *
     * @return string 'removed' or 'absent'
     */
    public function remove(int $productLinkId, int $stoleId): string
    {
        $deleted = $this->conn()->delete($this->resource->getTableName('catalog_product_link'), [
            'product_id = ?'        => $productLinkId,
            'linked_product_id = ?' => $stoleId,
            'link_type_id = ?'      => Link::LINK_TYPE_CROSSSELL,
        ]);
        return $deleted ? 'removed' : 'absent';
    }

    private function positionAttributeId(): int
    {
        if ($this->positionAttributeId === null) {
            $conn = $this->conn();
            $this->positionAttributeId = (int)$conn->fetchOne(
                $conn->select()->from($this->resource->getTableName('catalog_product_link_attribute'), ['product_link_attribute_id'])
                    ->where('link_type_id = ?', Link::LINK_TYPE_CROSSSELL)
                    ->where('product_link_attribute_code = ?', 'position')
            );
        }
        return $this->positionAttributeId;
    }

    private function conn(): AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
