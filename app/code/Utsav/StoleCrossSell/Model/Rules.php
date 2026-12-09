<?php
declare(strict_types=1);

namespace Utsav\StoleCrossSell\Model;

/**
 * Business rules: which stole goes with which product.
 *
 * 1. Color: the product's parent color picks the stole SKU (COLOR_TO_STOLE), anything
 *    else gets DEFAULT_STOLE. A Green stole is only ever added to Green products.
 * 2. Eligible categories: Saree, Salwar Kameez, Lehenga, Kidswear (all types/subtypes),
 *    Indowestern (except types Scarves & Stoles, Bottoms, Dupattas),
 *    Menswear (except subtypes Accessories, Lowers).
 * 3. Global blocklist: never Jewelry, Petticoats, Footwear, Bags, Blouse, Islamic Wear.
 *
 * Category paths are read as category / type / subtype, e.g.
 * "Saree / Banarasi Saree / Silk" -> category Saree, type Banarasi Saree, subtype Silk.
 */
class Rules
{
    public const COLOR_TO_STOLE = [
        'Green'    => 'MTE3038',
        'Pink'     => 'MTE3039',
        'Blue'     => 'MTE3040',
        'Purple'   => 'MTE3041',
        'White'    => 'MTE3030',
        'Red'      => 'MTE3042',
        'Yellow'   => 'MTE3043',
        'Orange'   => 'MTE3043',
        'Beige'    => 'MTE3044',
        'Black'    => 'MTE3045',
        'Grey'     => 'MTE3046',
        'Brown'    => 'MTE3047',
        'Multi'    => 'MTE3032',
        'Gold'     => 'MTE3048',
        'Silver'   => 'MTE3045',
        'Metallic' => 'MTE3044',
    ];

    /** All other colors */
    public const DEFAULT_STOLE = 'MTE3032';

    /** Other spellings of the colors above */
    public const COLOR_ALIASES = [
        'Gray'          => 'Grey',
        'Golden'        => 'Gold',
        'Multicolor'    => 'Multi',
        'Multicolour'   => 'Multi',
        'Multi Color'   => 'Multi',
        'Multi Colour'  => 'Multi',
        'Multicolored'  => 'Multi',
        'Multicoloured' => 'Multi',
    ];

    /** Canonical category => names it may have in the category tree */
    public const INCLUDED = [
        'Saree'         => ['Saree', 'Sarees', 'Sari'],
        'Salwar Kameez' => ['Salwar Kameez', 'Salwar Suit', 'Salwar Suits'],
        'Lehenga'       => ['Lehenga', 'Lehengas', 'Lehenga Choli', 'Lehenga Cholis'],
        'Indowestern'   => ['Indowestern', 'Indo Western', 'Indo-Western'],
        'Menswear'      => ['Menswear', 'Mens Wear', "Men's Wear", 'Men', 'Mens'],
        'Kidswear'      => ['Kidswear', 'Kids Wear', "Kid's Wear", 'Kids'],
    ];

    public const EXCLUDE_TYPES = [
        'Indowestern' => ['Scarves & Stoles', 'Scarf', 'Scarves', 'Stoles', 'Bottoms', 'Dupattas'],
    ];

    public const EXCLUDE_SUBTYPES = [
        'Menswear' => ['Accessories', 'Lowers'],
    ];

    public const BLOCKLIST = [
        'Jewelry', 'Jewellery', 'Petticoats', 'Footwear', 'Bags', 'Blouse', 'Blouses', 'Islamic Wear', 'Islamic',
    ];

    /** Categories that hold stoles themselves; stoles never get a stole */
    public const STOLE_CATEGORIES = ['Stole', 'Stoles', 'Scarves & Stoles'];

    private array $includedN = [];
    private array $excludeTypesN = [];
    private array $excludeSubtypesN = [];
    private array $blocklistN = [];
    private array $stoleN = [];
    private array $colorKey = [];

    public function __construct()
    {
        foreach (self::INCLUDED as $canon => $aliases) {
            foreach ($aliases as $alias) {
                $this->includedN[self::norm($alias)] = $canon;
            }
        }
        foreach (self::EXCLUDE_TYPES as $cat => $names) {
            $this->excludeTypesN[$cat] = array_flip(array_map([self::class, 'norm'], $names));
        }
        foreach (self::EXCLUDE_SUBTYPES as $cat => $names) {
            $this->excludeSubtypesN[$cat] = array_flip(array_map([self::class, 'norm'], $names));
        }
        $this->blocklistN = array_flip(array_map([self::class, 'norm'], self::BLOCKLIST));
        $this->stoleN = array_flip(array_map([self::class, 'norm'], self::STOLE_CATEGORIES));
        foreach (array_keys(self::COLOR_TO_STOLE) as $color) {
            $this->colorKey[self::colorNorm($color)] = $color;
        }
        foreach (self::COLOR_ALIASES as $alias => $color) {
            $this->colorKey[self::colorNorm($alias)] = $color;
        }
    }

    /**
     * Lowercase, letters/digits only, plural-insensitive:
     * 'Lehengas' == 'lehenga', 'Indo-Western' == 'indowestern', 'Scarves and Stoles' == 'Scarves & Stoles'.
     */
    public static function norm(string $s): string
    {
        $s = (string)preg_replace('/[^a-z0-9]/', '', strtolower($s));
        $s = str_replace('and', '', $s);
        $len = strlen($s);
        if ($len > 4 && substr($s, -2) === 'es' && preg_match('/(ss|sh|ch|x)$/', substr($s, 0, -2))) {
            return substr($s, 0, -2);
        }
        if ($len > 3 && substr($s, -1) === 's' && substr($s, -2) !== 'ss') {
            return substr($s, 0, -1);
        }
        return $s;
    }

    private static function colorNorm(string $s): string
    {
        return (string)preg_replace('/[^a-z0-9]/', '', strtolower($s));
    }

    /** @return string[] every stole SKU this module can add */
    public function getStoleSkus(): array
    {
        return array_values(array_unique(array_merge(array_values(self::COLOR_TO_STOLE), [self::DEFAULT_STOLE])));
    }

    /** Canonical color name, or null when it falls under "all others" */
    public function canonicalColor(?string $color): ?string
    {
        return $this->colorKey[self::colorNorm((string)$color)] ?? null;
    }

    public function stoleForColor(?string $color): string
    {
        $canon = $this->canonicalColor($color);
        return $canon !== null ? self::COLOR_TO_STOLE[$canon] : self::DEFAULT_STOLE;
    }

    /**
     * Why a product may NOT get a stole, or null when it is eligible.
     *
     * @param string[][] $paths category name paths below the store root,
     *                          e.g. [['Saree', 'Banarasi Saree', 'Silk'], ['New Arrivals']]
     */
    public function ineligibleReason(array $paths): ?string
    {
        $all = [];
        foreach ($paths as $path) {
            foreach ($path as $seg) {
                $all[self::norm((string)$seg)] = true;
            }
        }
        $inIncluded = (bool)array_intersect_key($all, $this->includedN);

        if (array_intersect_key($all, $this->stoleN) && !$inIncluded) {
            return 'is a stole';
        }
        if (array_intersect_key($all, $this->blocklistN)) {
            return 'blocked category';
        }
        if (!$inIncluded) {
            return 'category not included';
        }
        foreach ($paths as $path) {
            $path = array_values($path);
            foreach ($path as $i => $seg) {
                $cat = $this->includedN[self::norm((string)$seg)] ?? null;
                if ($cat === null) {
                    continue;
                }
                $type = self::norm((string)($path[$i + 1] ?? ''));
                $sub = self::norm((string)($path[$i + 2] ?? ''));
                if (!isset($this->excludeTypesN[$cat][$type]) && !isset($this->excludeSubtypesN[$cat][$sub])) {
                    return null; // at least one eligible placement
                }
                break;
            }
        }
        return 'type/subtype excluded';
    }
}
