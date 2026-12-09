# Utsav_StoleCrossSell

Appends the color-matched stole to each eligible product's **cross-sells** (the FBT section).
Existing cross-sells are kept; the stole goes after them.

Rules (in `Model/Rules.php`):
- Color: Green MTE3038, Pink MTE3039, Blue MTE3040, Purple MTE3041, White MTE3030, Red MTE3042,
  Yellow/Orange MTE3043, Beige/Metallic MTE3044, Black/Silver MTE3045, Grey MTE3046, Brown MTE3047,
  Gold MTE3048, Multi MTE3032, all others MTE3032.
- Included: Saree, Salwar Kameez, Lehenga, Kidswear (all); Indowestern except types Scarves & Stoles,
  Bottoms, Dupattas; Menswear except subtypes Accessories, Lowers.
- Never: Jewelry, Petticoats, Footwear, Bags, Blouse, Islamic Wear.

## Install
    bin/magento module:enable Utsav_StoleCrossSell
    bin/magento setup:di:compile        # only if not in developer mode

The color attribute (default `parent_color`) is set in Stores > Configuration > Catalog > Stole FBT Cross-sell.

## Usage
CSV for Import (database untouched):

    bin/magento utsav:stole-fbt:sync --csv=var/export/stole_fbt_crosssell.csv

Columns: `sku, crosssell_skus, crosssell_position`. `crosssell_skus` = existing cross-sells + the stole.
Import with System > Data Transfer > Import, Entity Type **Products**, Import Behavior **Add/Update**.

Other options:

    bin/magento utsav:stole-fbt:sync --dry-run             # list what would be added
    bin/magento utsav:stole-fbt:sync                       # append directly in the database
    bin/magento utsav:stole-fbt:sync --sku=SAR1001 --sku=SAR1002
    bin/magento utsav:stole-fbt:sync --remove              # undo: remove the rule's stole again

## Upload a cross-sell CSV from the terminal
CSV with columns `sku,crosssell_skus` (e.g. `SAR1001,"MTE3038"` or `SAR1001,"A,B,MTE3038"`).
Each SKU is appended to the product's existing cross-sells; existing links are left alone.

    bin/magento utsav:crosssell:import var/import/crosssell.csv --dry-run   # check first
    bin/magento utsav:crosssell:import var/import/crosssell.csv

Products saved in the admin get their stole appended automatically.
After changes: `bin/magento cache:clean full_page block_html`.
