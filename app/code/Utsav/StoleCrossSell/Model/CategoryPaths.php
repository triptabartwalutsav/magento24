<?php
declare(strict_types=1);

namespace Utsav\StoleCrossSell\Model;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;

/**
 * Turns category ids into name paths below the store root, e.g. id 812 -> ['Saree', 'Banarasi Saree'].
 * All category names are loaded once (admin store) and kept for the request.
 */
class CategoryPaths
{
    /** Root Catalog is level 0, the store root ("Default Category") level 1 */
    private const FIRST_LEVEL = 2;

    private CollectionFactory $collectionFactory;

    /** @var array<int, array{name: string, path: string, level: int}>|null */
    private ?array $categories = null;

    public function __construct(CollectionFactory $collectionFactory)
    {
        $this->collectionFactory = $collectionFactory;
    }

    /**
     * @param int[]|string[] $categoryIds
     * @return string[][]
     */
    public function getPaths(array $categoryIds): array
    {
        $categories = $this->load();
        $paths = [];
        foreach ($categoryIds as $id) {
            if (!isset($categories[(int)$id])) {
                continue;
            }
            $names = [];
            foreach (explode('/', $categories[(int)$id]['path']) as $pathId) {
                $cat = $categories[(int)$pathId] ?? null;
                if ($cat !== null && $cat['level'] >= self::FIRST_LEVEL) {
                    $names[] = $cat['name'];
                }
            }
            if ($names) {
                $paths[] = $names;
            }
        }
        return $paths;
    }

    private function load(): array
    {
        if ($this->categories === null) {
            $this->categories = [];
            $collection = $this->collectionFactory->create();
            $collection->setStoreId(0)->addAttributeToSelect('name');
            foreach ($collection as $category) {
                $this->categories[(int)$category->getId()] = [
                    'name'  => (string)$category->getName(),
                    'path'  => (string)$category->getPath(),
                    'level' => (int)$category->getLevel(),
                ];
            }
        }
        return $this->categories;
    }
}
