<?php

namespace App\Services\Import;

use App\Models\Product;
use Illuminate\Validation\ValidationException;

class ImportColumnMapper
{
    /**
     * Description columns are MySQL TEXT (65,535 bytes). Cap imported values so
     * a huge spreadsheet cell (up to 32,767 chars) can never crash the insert,
     * while original_data still keeps the full sheet value for export.
     */
    private const MAX_DESCRIPTION_CHARS = 16000;

    private const MAX_SHORT_DESCRIPTION_CHARS = 4000;

    /**
     * Only these units are treated as a product size when derived from the
     * quantity column. Stock counts (e.g. quantity=10 with unit "0" or empty
     * in the catalog sheet) must never become a fake size like "10 0".
     *
     * @var array<int, string>
     */
    private const MEASUREMENT_UNITS = [
        'mg', 'g', 'gm', 'gram', 'grams', 'kg', 'kilogram',
        'ml', 'milliliter', 'millilitre', 'cl', 'dl', 'l', 'liter', 'litre', 'ltr',
        'oz', 'fl oz',
    ];

    /**
     * Target product fields mapped from workbook columns.
     *
     * @var array<string, array{label: string, aliases: array<int, string>}>
     */
    public const TARGETS = [
        'productid' => ['label' => 'Product ID', 'aliases' => ['productid', 'product_id', 'id']],
        'sku' => ['label' => 'SKU', 'aliases' => ['sku', 'sku_code', 'code']],
        'barcode' => ['label' => 'Barcode (اختياري)', 'aliases' => ['barcode', 'ean', 'upc', 'gtin']],
        'name_en' => ['label' => 'الاسم بالإنجليزي', 'aliases' => ['name_en', 'english_name', 'nameenglish']],
        'name_ar' => ['label' => 'الاسم بالعربي', 'aliases' => ['name_ar', 'arabic_name', 'namearabic']],
        'brand' => ['label' => 'الماركة (Brand)', 'aliases' => ['brand', 'brands', 'brand_name']],
        'line' => ['label' => 'الخط (Line)', 'aliases' => ['line', 'product_line']],
        'variant' => ['label' => 'الدرجة / اللون (Shade)', 'aliases' => ['variant', 'shade', 'color', 'colour']],
        'size' => ['label' => 'الحجم (Size)', 'aliases' => ['size', 'product_size']],
        'description_en' => ['label' => 'الوصف بالإنجليزي', 'aliases' => ['description_en', 'descriptionenglish']],
        'description_ar' => ['label' => 'الوصف بالعربي', 'aliases' => ['description_ar', 'descriptionarabic']],
        'short_description_en' => ['label' => 'الوصف المختصر بالإنجليزي', 'aliases' => ['short_description_en', 'shortdescription_en', 'short_descriptionenglish']],
        'short_description_ar' => ['label' => 'الوصف المختصر بالعربي', 'aliases' => ['short_description_ar', 'shortdescription_ar', 'short_descriptionarabic']],
        'reference_image_url' => ['label' => 'رابط الصورة المرجعية (MainImageLink)', 'aliases' => ['mainimagelink', 'main_image_link', 'reference_image_url', 'referenceimageurl', 'image_url', 'image']],
    ];

    /**
     * @param  array<int, string>  $headers
     * @return array<string, string|null>
     */
    public function autoMap(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $header) {
            $normalized[$this->normalize($header)] = $header;
        }

        $mapping = [];
        foreach (self::TARGETS as $target => $definition) {
            $mapping[$target] = null;
            foreach ($definition['aliases'] as $alias) {
                $key = $this->normalize($alias);
                if (isset($normalized[$key])) {
                    $mapping[$target] = $normalized[$key];
                    break;
                }
            }
        }

        return $mapping;
    }

    /**
     * Merge a user provided mapping over the existing one and validate that
     * every selected source column exists in the workbook headers.
     *
     * @param  array<string, mixed>  $mapping
     * @param  array<int, string>  $headers
     * @return array<string, string|null>
     */
    public function normalizeMapping(array $mapping, array $headers): array
    {
        $available = array_fill_keys($headers, true);
        $normalized = [];

        foreach (self::TARGETS as $target => $definition) {
            $value = $mapping[$target] ?? null;

            if ($value === null || $value === '') {
                $normalized[$target] = null;
                continue;
            }

            if (! is_string($value) || ! isset($available[$value])) {
                throw ValidationException::withMessages([
                    'column_mapping.'.$target => ['العمود المختار لـ '.$definition['label'].' مش موجود في الملف.'],
                ]);
            }

            $normalized[$target] = $value;
        }

        return $normalized;
    }

    /**
     * Build the product columns for one sheet row. Every source value is also
     * kept untouched in original_data by the caller.
     *
     * @param  array<string, string|null>  $values
     * @param  array<string, string|null>  $mapping
     * @return array<string, mixed>
     */
    public function rowToProductAttributes(array $values, array $mapping): array
    {
        $get = function (string $target) use ($values, $mapping): ?string {
            $header = $mapping[$target] ?? null;
            if ($header === null) {
                return null;
            }

            $raw = $values[$header] ?? null;
            if (! is_string($raw)) {
                return null;
            }

            $trimmed = trim($raw);

            return $trimmed === '' ? null : $trimmed;
        };

        $barcode = $get('barcode');
        if ($barcode !== null && strlen($barcode) > 32) {
            $barcode = null;
        }

        $size = $this->limit($get('size'), 255);
        if ($size === null) {
            // The catalog sheet has no Size column. Only derive a size when
            // quantity is paired with a recognised measurement unit (e.g.
            // "50" + "ml" -> "50 ml"); the real sheet stores stock quantities
            // with a "0"/empty measurement_unit, which is not a size.
            $size = $this->deriveSizeFromQuantity($values);
        }

        $attributes = [
            'productid' => $this->limit($get('productid'), 255),
            'sku' => $this->limit($get('sku'), 255),
            'barcode' => $barcode,
            'name_en' => $this->limit($get('name_en'), 255),
            'name_ar' => $this->limit($get('name_ar'), 255),
            'brand' => $this->limit($get('brand'), 255),
            'line' => $this->limit($get('line'), 255),
            'variant' => $this->limit($get('variant'), 255),
            'size' => $size,
            'description_en' => $this->limit($get('description_en'), self::MAX_DESCRIPTION_CHARS),
            'description_ar' => $this->limit($get('description_ar'), self::MAX_DESCRIPTION_CHARS),
            'short_description_en' => $this->limit($get('short_description_en'), self::MAX_SHORT_DESCRIPTION_CHARS),
            'short_description_ar' => $this->limit($get('short_description_ar'), self::MAX_SHORT_DESCRIPTION_CHARS),
            'reference_image_url' => $this->normalizeHttpUrl($get('reference_image_url')),
            'status' => Product::STATUS_PENDING,
        ];

        return $attributes;
    }

    /**
     * @param  array<string, string|null>  $values
     */
    private function deriveSizeFromQuantity(array $values): ?string
    {
        $quantity = $this->valueByHeader($values, ['quantity', 'productquantity']);
        $unit = $this->valueByHeader($values, ['measurementunit', 'unit', 'measurement']);

        if ($quantity === null || $unit === null || ! is_numeric($quantity) || (float) $quantity <= 0) {
            return null;
        }

        $normalizedUnit = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $unit) ?? $unit));
        if (! in_array($normalizedUnit, self::MEASUREMENT_UNITS, true)) {
            return null;
        }

        return $this->limit(trim($quantity).' '.trim($unit), 255);
    }

    private function normalize(string $header): string
    {
        return preg_replace('/[\s_\-]+/', '', mb_strtolower(trim($header))) ?? '';
    }

    /**
     * @param  array<string, string|null>  $values
     * @param  array<int, string>  $normalizedAliases
     */
    private function valueByHeader(array $values, array $normalizedAliases): ?string
    {
        foreach ($values as $header => $value) {
            if ($value === null || ! is_string($value)) {
                continue;
            }

            if (in_array($this->normalize((string) $header), $normalizedAliases, true)) {
                $trimmed = trim($value);
                if ($trimmed !== '') {
                    return $trimmed;
                }
            }
        }

        return null;
    }

    private function limit(?string $value, int $length): ?string
    {
        if ($value === null) {
            return null;
        }

        return mb_substr($value, 0, $length);
    }

    private function normalizeHttpUrl(?string $value): ?string
    {
        if ($value === null || mb_strlen($value) > 2048) {
            return null;
        }

        if (! preg_match('#^https?://#i', $value)) {
            return null;
        }

        $host = parse_url($value, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $value : null;
    }
}
