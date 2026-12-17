# Task: Product Data & Image Enrichment Website

Read AGENTS.md and PROGRESS.md first and follow them. Reply to me in Arabic.

## Goal
A web app where I either enter one international barcode (EAN-8/13, UPC-A, GTIN) or product name, or upload an Excel file with many products. For each product it finds data and several high-resolution images, puts them on a white background, produces a commercial name, description and short description in Arabic and English, lets me review, and exports to Excel. Products are mainly cosmetics and personal care, sold in Egypt.

## Stack
Laravel (latest stable), Vue 3, MySQL, Laravel queues (database driver), maatwebsite/excel or PhpSpreadsheet, `rembg` (Python) for background removal. UI in Arabic (RTL). Check my installed versions and OS before scaffolding.

## The real input file
`DRAFTTTTTT_omar_22.xlsx` (put it in `storage/samples/`). Sheet1: 717 rows. Columns in order:
productid, sku, name_en, name_ar, name_chin, description_en, description_ar, description_chin, short_description_en, short_description_ar, productavail, quantity, price, sale_price, has_sale, measurement_unit, minimumproductquant, maximumproductquant, maximumproductquantityperday, orderedquantity, productcashbackvalue, productindex, deliverydatetext, quantavailtype, productshippingfees, cost_price, vendorname, vendorphone, vendorproviderid, productcanrate, isrequiredsubscription, is_unify_variants_quantity, prodaffpercentprofit, lastquantityadded, tags, refcollectionid, collectionname, MainImageLink, productsitelink

Facts to handle:
- There is NO barcode column. Barcode is optional everywhere; fall back to name search. Never invent a barcode.
- Many rows share name_en but differ in name_ar (colour, variant). Match on both names, size and shade number.
- Some SKUs are duplicated (BEA1308, BEA1309): flag them, do not merge silently.
- Names may contain trailing internal codes (e.g. "223", "616", "% 15"). Do not treat them as size or barcode.
- MainImageLink (webp, present on most rows) is the reference image for verifying candidates.

## Pipeline (one queued job per product, idempotent)
1. Barcode present: validate check digit; query Open Beauty Facts, then Open Food Facts, then Open Products Facts; accept only an exact barcode match.
2. Otherwise, or if nothing found: build queries from brand, name_en, name_ar, size, shade; call Serper web and image search (Google results). Keep the search provider behind an interface so others can be added. Do not use Google Custom Search JSON API or Bing Search API (discontinued).
3. Candidates: download up to 10, reject corrupt files and images with longest side < 800px (configurable), remove duplicates by perceptual hash. Never upscale and call it high resolution.
4. Verify with a vision model: same brand, line, variant/colour and size as the product (compare with the reference image). Return JSON {is_match, confidence, reason}. Below 0.85 = needs_review.
5. Keep 3-5 best images per product. Remove background with rembg (try birefnet-general and isnet-general-use), composite on pure white #FFFFFF, center, ~8% padding, square 1200x1200 (or source size if smaller), save JPG quality 92. Keep originals. Flag bad cut-outs (transparent or white bottles) for review.
6. Text: commercial name = Brand + Line + Product type + Variant + Size, in natural Arabic and English. Descriptions in both languages based only on found sources and the sheet data; no invented ingredients or medical claims. Store source URLs.
7. If there is no confident result, keep the existing data and status needs_review or not_found. No fabricated data or images.

## Screens
- Single search (barcode or name).
- Upload: preview, column mapping, choose number of rows (test first), start/pause/resume.
- Progress: total, done, needs review, failed, estimated API calls used.
- Review: old vs new side by side, image gallery, pick and reorder main image, delete, manual upload, edit texts, approve.
- Settings: API keys, thresholds, images per product, public image base URL.

## Export
- Sheet1: same 39 columns, same order and names, values kept as text (ids, SKU, prices, leading zeros). Update only name_en, name_ar, description_*, short_description_* and MainImageLink, and only for approved products.
- Sheet2 "extra": productid, sku, barcode, image URLs 1-5, status, confidence, sources.
- ZIP of images: {sku}/1.jpg, 2.jpg ... (use productid if SKU is duplicated or empty).
- MainImageLink uses the public base URL (local disk or S3, configurable). If none is set, leave the original link.

## Reliability
Keys in .env (never hardcoded), .env.example, rate limiting, retries with backoff, timeouts, cache search results so reruns cost nothing, logs, clear difference between "API error" and "no results". Block downloads from private/internal network addresses.

## Workflow
Work in phases: (1) setup + DB, (2) single product search, (3) images, (4) AI text, (5) review UI, (6) bulk Excel, (7) export. After each phase run tests (mock external APIs), show me how to try it, update PROGRESS.md, and wait for my OK. Verify current API docs, model names and limits before integrating. Before the full run, test 20 rows from different categories and report accuracy and estimated cost.
