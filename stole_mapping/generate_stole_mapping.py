#!/usr/bin/env python3
"""
Stole -> Parent product mapping generator.

Reads a catalog CSV (e.g. Magento product export) and writes the mapping as CSV
and as a MySQL script (CREATE TABLE + INSERT) to load
into the DB, following these rules:

1. Color match: a stole maps only to parent products with the SAME parent color.
2. Eligible parent categories:
     Saree, Salwar Kameez, Lehenga, Kidswear      -> all types/subtypes
     Indowestern  -> excluding types:    Scarves & Stoles, Bottoms, Dupattas
     Menswear     -> excluding subtypes: Accessories, Lowers
3. Global blocklist (never mapped, checked in category/type/subtype):
     Jewelry, Petticoats, Footwear, Bags, Blouse, Islamic Wear

Usage:
  python3 generate_stole_mapping.py catalog.csv -o out_dir
  python3 generate_stole_mapping.py catalog.csv --sku-col sku --color-col parent_color \
      --category-col categories --type-col product_type_attr --subtype-col sub_type

If --type-col / --subtype-col are not given, type and subtype are taken from the
category path: "Default Category/Saree/Banarasi Saree/Silk" ->
category=Saree, type=Banarasi Saree, subtype=Silk.
"""
import argparse
import csv
import os
import re
import sys
from collections import defaultdict


def norm(s):
    """lowercase, alnum only, singular-ish: 'Lehengas' == 'lehenga', 'Indo-Western' == 'indowestern'."""
    s = re.sub(r"[^a-z0-9]", "", (s or "").lower())
    s = s.replace("and", "")  # 'Scarves and Stoles' == 'Scarves & Stoles'
    if s.endswith("es") and len(s) > 4 and s[:-2].endswith(("ss", "sh", "ch", "x")):
        s = s[:-2]
    elif s.endswith("s") and not s.endswith("ss") and len(s) > 3:
        s = s[:-1]
    return s


# Canonical category -> accepted spellings in the catalog
INCLUDED = {
    "Saree": ["Saree", "Sarees", "Sari"],
    "Salwar Kameez": ["Salwar Kameez", "Salwar Suit", "Salwar Suits"],
    "Lehenga": ["Lehenga", "Lehengas", "Lehenga Choli", "Lehenga Cholis"],
    "Indowestern": ["Indowestern", "Indo Western", "Indo-Western"],
    "Menswear": ["Menswear", "Mens Wear", "Men's Wear", "Men", "Mens"],
    "Kidswear": ["Kidswear", "Kids Wear", "Kid's Wear", "Kids"],
}
EXCLUDE_TYPES = {"Indowestern": ["Scarves & Stoles", "Scarf", "Scarves", "Stoles", "Bottoms", "Dupattas"]}
EXCLUDE_SUBTYPES = {"Menswear": ["Accessories", "Lowers"]}
BLOCKLIST = ["Jewelry", "Jewellery", "Petticoats", "Footwear", "Bags", "Blouse", "Blouses",
             "Islamic Wear", "Islamic"]
STOLE_NAMES = ["Stole", "Stoles", "Scarves & Stoles"]

INCLUDED_N = {norm(a): canon for canon, aliases in INCLUDED.items() for a in aliases}
EXCLUDE_TYPES_N = {k: {norm(x) for x in v} for k, v in EXCLUDE_TYPES.items()}
EXCLUDE_SUBTYPES_N = {k: {norm(x) for x in v} for k, v in EXCLUDE_SUBTYPES.items()}
BLOCKLIST_N = {norm(x) for x in BLOCKLIST}
STOLE_N = {norm(x) for x in STOLE_NAMES}


def split_paths(cat_value):
    """Magento 'categories' column: comma-separated paths, '/'-separated levels."""
    paths = []
    for p in re.split(r",(?=\s*[^,/]*/)|,", cat_value or ""):
        segs = [s.strip() for s in p.split("/") if s.strip()]
        if segs and norm(segs[0]) in ("defaultcategory", "root", "rootcatalog"):
            segs = segs[1:]
        if segs:
            paths.append(segs)
    return paths


def classify(row, a):
    """Return (is_stole, list of (category, type, subtype)) for a row."""
    paths = split_paths(row.get(a.category_col, ""))
    explicit_type = row.get(a.type_col, "").strip() if a.type_col else None
    explicit_sub = row.get(a.subtype_col, "").strip() if a.subtype_col else None

    all_segs = {norm(s) for p in paths for s in p}
    if explicit_type:
        all_segs.add(norm(explicit_type))
    if explicit_sub:
        all_segs.add(norm(explicit_sub))

    # A stole is an item in the Stole category, not one filed under an apparel category
    is_stole = bool(all_segs & STOLE_N) and not (all_segs & set(INCLUDED_N))
    blocked = bool(all_segs & BLOCKLIST_N)

    placements = []
    for segs in paths:
        for i, s in enumerate(segs):
            if norm(s) in INCLUDED_N:
                cat = INCLUDED_N[norm(s)]
                typ = explicit_type if explicit_type is not None else (segs[i + 1] if i + 1 < len(segs) else "")
                sub = explicit_sub if explicit_sub is not None else (segs[i + 2] if i + 2 < len(segs) else "")
                placements.append((cat, typ, sub))
                break
    return is_stole, blocked, placements


def eligible(placement):
    cat, typ, sub = placement
    if norm(typ) in EXCLUDE_TYPES_N.get(cat, set()):
        return False
    if norm(sub) in EXCLUDE_SUBTYPES_N.get(cat, set()):
        return False
    if norm(typ) in BLOCKLIST_N or norm(sub) in BLOCKLIST_N:
        return False
    return True


def sql_str(v):
    return "'" + str(v).replace("\\", "\\\\").replace("'", "\\'") + "'"


def write_sql(path, table, rows, batch_size):
    """MySQL script: create table (if missing) and insert rows in batches.
    Re-running is safe: an existing (stole_sku, parent_sku) pair is updated, not duplicated."""
    t = "`" + table.replace("`", "") + "`"
    cols = "(`stole_sku`, `parent_sku`, `color`, `parent_category`, `parent_type`, `parent_subtype`, `position`)"
    with open(path, "w", encoding="utf-8") as f:
        f.write(f"""-- Stole -> parent product mapping ({len(rows)} rows)
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS {t} (
  `entity_id`       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `stole_sku`       VARCHAR(64)  NOT NULL,
  `parent_sku`      VARCHAR(64)  NOT NULL,
  `color`           VARCHAR(64)  NOT NULL,
  `parent_category` VARCHAR(64)  NOT NULL,
  `parent_type`     VARCHAR(128) NULL,
  `parent_subtype`  VARCHAR(128) NULL,
  `position`        INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`entity_id`),
  UNIQUE KEY `UNQ_STOLE_PARENT` (`stole_sku`, `parent_sku`),
  KEY `IDX_PARENT_SKU` (`parent_sku`),
  KEY `IDX_COLOR` (`color`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='Stole to parent product mapping by color';

START TRANSACTION;
""")
        for i in range(0, len(rows), batch_size):
            vals = ",\n".join(
                "(" + ", ".join(
                    "NULL" if (j in (4, 5) and v == "") else (str(v) if j == 6 else sql_str(v))
                    for j, v in enumerate(r)) + ")"
                for r in rows[i:i + batch_size])
            f.write(f"\nINSERT INTO {t} {cols} VALUES\n{vals}\n"
                    "ON DUPLICATE KEY UPDATE `color` = VALUES(`color`), `parent_category` = VALUES(`parent_category`),\n"
                    "  `parent_type` = VALUES(`parent_type`), `parent_subtype` = VALUES(`parent_subtype`), "
                    "`position` = VALUES(`position`);\n")
        f.write("\nCOMMIT;\n")


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("catalog_csv")
    ap.add_argument("-o", "--out-dir", default=".")
    ap.add_argument("--table", default="stole_product_mapping", help="DB table name for the SQL file")
    ap.add_argument("--batch-size", type=int, default=1000, help="rows per INSERT statement")
    ap.add_argument("--sku-col", default="sku")
    ap.add_argument("--color-col", default="parent_color")
    ap.add_argument("--category-col", default="categories")
    ap.add_argument("--type-col", default=None)
    ap.add_argument("--subtype-col", default=None)
    ap.add_argument("--status-col", default=None, help="optional: only rows where this column is 1/Enabled")
    a = ap.parse_args()

    with open(a.catalog_csv, newline="", encoding="utf-8-sig") as f:
        reader = csv.DictReader(f)
        missing = [c for c in (a.sku_col, a.color_col, a.category_col, a.type_col, a.subtype_col, a.status_col)
                   if c and c not in reader.fieldnames]
        if missing:
            sys.exit(f"Columns not found in CSV: {missing}\nAvailable: {reader.fieldnames}")
        rows = list(reader)

    stoles = defaultdict(list)     # color -> [stole_sku]
    parents = defaultdict(list)    # color -> [(sku, cat, type, sub)]
    skipped = defaultdict(int)
    seen = set()

    for r in rows:
        sku = (r.get(a.sku_col) or "").strip()
        if not sku or sku in seen:
            continue
        seen.add(sku)
        if a.status_col and (r.get(a.status_col) or "").strip().lower() not in ("1", "enabled", "yes", "true"):
            skipped["disabled"] += 1
            continue
        color = (r.get(a.color_col) or "").strip()
        is_stole, blocked, placements = classify(r, a)
        if is_stole:
            if color:
                stoles[color.lower()].append(sku)
            else:
                skipped["stole_without_color"] += 1
            continue
        if blocked:
            skipped["global_blocklist"] += 1
            continue
        ok = [p for p in placements if eligible(p)]
        if not placements:
            skipped["category_not_included"] += 1
            continue
        if not ok:
            skipped["type_subtype_excluded"] += 1
            continue
        if not color:
            skipped["parent_without_color"] += 1
            continue
        cat, typ, sub = ok[0]
        parents[color.lower()].append((sku, color, cat, typ, sub))

    os.makedirs(a.out_dir, exist_ok=True)
    flat_path = os.path.join(a.out_dir, "stole_product_mapping.csv")
    mag_path = os.path.join(a.out_dir, "magento_crosssell_import.csv")
    n = 0
    sql_rows = []
    by_parent = defaultdict(list)
    with open(flat_path, "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["stole_sku", "parent_sku", "color", "parent_category", "parent_type", "parent_subtype", "position"])
        for ckey in sorted(stoles):
            for psku, color, cat, typ, sub in parents.get(ckey, []):
                for pos, ssku in enumerate(stoles[ckey], 1):
                    w.writerow([ssku, psku, color, cat, typ, sub, pos])
                    by_parent[psku].append(ssku)
                    sql_rows.append((ssku, psku, color, cat, typ, sub, pos))
                    n += 1
    with open(mag_path, "w", newline="", encoding="utf-8") as f:
        w = csv.writer(f)
        w.writerow(["sku", "crosssell_skus"])
        for psku, sskus in by_parent.items():
            w.writerow([psku, ",".join(sskus)])

    sql_path = os.path.join(a.out_dir, "stole_product_mapping.sql")
    write_sql(sql_path, a.table, sql_rows, a.batch_size)

    print(f"Stoles: {sum(map(len, stoles.values()))} | Eligible parents: {sum(map(len, parents.values()))}")
    print(f"Mapping rows written: {n} -> {flat_path}")
    print(f"Parents with stoles:  {len(by_parent)} -> {mag_path}")
    print(f"SQL (CREATE + INSERT): {sql_path}")
    for c in sorted(set(stoles) - set(parents)):
        print(f"  note: no eligible parents for color '{c}' ({len(stoles[c])} stoles)")
    if skipped:
        print("Skipped:", dict(skipped))


if __name__ == "__main__":
    main()
