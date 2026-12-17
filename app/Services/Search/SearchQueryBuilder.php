<?php

namespace App\Services\Search;

class SearchQueryBuilder
{
    /**
     * Build web and image queries from barcode, brand, name_en, name_ar, size and shade.
     *
     * @param  array{barcode?: string|null, brand?: string|null, name_en?: string|null, name_ar?: string|null, size?: string|null, shade?: string|null}  $input
     * @return array{web: array<int, array{query: string, hl: string, source: string}>, image: array<int, array{query: string, hl: string, source: string}>}
     */
    public function build(array $input): array
    {
        $brand = $this->clean($input['brand'] ?? null);
        $nameEn = $this->stripTrailingCodes($this->clean($input['name_en'] ?? null));
        $nameAr = $this->stripTrailingCodes($this->clean($input['name_ar'] ?? null));
        $size = $this->clean($input['size'] ?? null);
        $shade = $this->clean($input['shade'] ?? null);
        $barcode = $this->clean($input['barcode'] ?? null);

        $candidates = [];

        if ($barcode !== null) {
            $candidates[] = $this->makeQuery($barcode, 'barcode');
        }

        $enQuery = $this->compose($brand, $nameEn, $size, $shade);
        if ($enQuery !== null) {
            $candidates[] = $this->makeQuery($enQuery, 'name_en');
        }

        $arQuery = $this->compose($brand, $nameAr, $size, $shade);
        if ($arQuery !== null) {
            $candidates[] = $this->makeQuery($arQuery, 'name_ar');
        }

        // Deduplicate while preserving priority order.
        $seen = [];
        $unique = [];
        foreach ($candidates as $candidate) {
            $key = mb_strtolower($candidate['query']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $candidate;
        }

        $maxWeb = max(1, (int) config('snapcode.serper.max_web_queries', 2));
        $maxImage = max(1, (int) config('snapcode.serper.max_image_queries', 1));

        $web = array_slice($unique, 0, $maxWeb);

        $namedQueries = array_values(array_filter($unique, fn (array $q) => $q['source'] !== 'barcode'));
        $imagePool = $namedQueries !== [] ? $namedQueries : $unique;
        $image = array_slice($imagePool, 0, $maxImage);

        return [
            'web' => $web,
            'image' => $image,
        ];
    }

    private function makeQuery(string $query, string $source): array
    {
        $hl = preg_match('/\p{Arabic}/u', $query) ? 'ar' : 'en';

        return [
            'query' => $query,
            'hl' => $hl,
            'source' => $source,
        ];
    }

    /**
     * Build a query from brand/name/size/shade without duplicating text that
     * is already present in the name.
     */
    private function compose(?string $brand, ?string $name, ?string $size, ?string $shade): ?string
    {
        $brand = $this->clean($brand);
        $name = $this->clean($name);
        $size = $this->clean($size);
        $shade = $this->clean($shade);

        if ($name === null) {
            // Without a product name, combine whatever identifying tokens we have.
            $tokens = array_values(array_filter([$brand, $size, $shade], fn ($part) => $part !== null));

            return $tokens === [] ? null : $this->collapse(implode(' ', $tokens));
        }

        $query = $name;

        if ($brand !== null && ! $this->isAlreadyPresent($query, $brand)) {
            $query = $brand.' '.$query;
        }

        foreach ([$size, $shade] as $part) {
            if ($part !== null && ! $this->isAlreadyPresent($query, $part)) {
                $query .= ' '.$part;
            }
        }

        return $this->collapse($query);
    }

    private function isAlreadyPresent(string $haystack, string $needle): bool
    {
        $haystackLower = mb_strtolower($haystack);
        $needleLower = mb_strtolower($needle);

        if (str_contains($haystackLower, $needleLower)) {
            return true;
        }

        // Treat a size/shade token whose numeric part is already in the name as present.
        if (preg_match('/\d+(?:[.,]\d+)?/', $needle, $match)) {
            if (preg_match('/(?<!\d)'.preg_quote($match[0], '/').'(?!\d)/', $haystack)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Remove trailing internal codes appended to product names (e.g. "223",
     * "616", "% 15", "%20", "20%عرض") so they are not mistaken for a size or
     * barcode. Shade numbers explicitly labelled with "shade"/"رقم" are kept.
     */
    private function stripTrailingCodes(?string $name): ?string
    {
        if ($name === null) {
            return null;
        }

        $previous = null;
        while ($previous !== $name) {
            $previous = $name;

            // Remove discount markers anywhere near the end (e.g. "20%عرض").
            $name = preg_replace('/(?<=\s)\d{1,3}\s*%\s*(?:خصم|عرض)\S*/u', '', $name) ?? $name;
            // Strip a trailing "% 15" / "15%" (with optional Arabic label).
            $name = preg_replace('/\s*%\s*\d{1,3}\s*(?:خصم|عرض)?\s*$/u', '', $name) ?? $name;
            $name = preg_replace('/\s*\d{1,3}\s*%\s*(?:خصم|عرض)?\s*$/u', '', $name) ?? $name;
            // Strip a trailing standalone 3-4 digit internal code unless it is
            // explicitly introduced as a shade/number.
            if (preg_match('/^(.*\S)\s+[-–]?\s*(\d{3,4})\s*$/u', $name, $match)) {
                $prefix = $match[1];
                if (preg_match('/\p{L}/u', $prefix) && ! preg_match('/(?:shade|رقم)\s*$/iu', $prefix)) {
                    $name = $prefix;
                }
            }

            $name = $this->collapse($name);
        }

        return $name === '' ? null : $name;
    }

    private function clean(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function collapse(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
