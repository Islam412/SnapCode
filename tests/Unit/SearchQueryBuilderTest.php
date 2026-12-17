<?php

namespace Tests\Unit;

use App\Services\Search\SearchQueryBuilder;
use Tests\TestCase;

class SearchQueryBuilderTest extends TestCase
{
    public function test_it_builds_english_and_arabic_queries_without_duplicating_brand_or_size(): void
    {
        config([
            'snapcode.serper.max_web_queries' => 2,
            'snapcode.serper.max_image_queries' => 1,
        ]);

        $builder = new SearchQueryBuilder;

        $queries = $builder->build([
            'brand' => 'Bionnex',
            'name_en' => 'Bionnex Perfederm Cracked Heel Cream 50 ml 534',
            'name_ar' => 'بايو نيكس كريم بيرفيديرم لتشققات الكعبين 50 مل 534',
            'size' => '50 ml',
        ]);

        $this->assertCount(2, $queries['web']);
        $this->assertSame('en', $queries['web'][0]['hl']);
        $this->assertSame('Bionnex Perfederm Cracked Heel Cream 50 ml', $queries['web'][0]['query']);
        $this->assertSame('ar', $queries['web'][1]['hl']);
        $this->assertSame('Bionnex بايو نيكس كريم بيرفيديرم لتشققات الكعبين 50 مل', $queries['web'][1]['query']);

        $this->assertCount(1, $queries['image']);
        $this->assertSame('Bionnex Perfederm Cracked Heel Cream 50 ml', $queries['image'][0]['query']);
    }

    public function test_it_strips_trailing_internal_codes_and_discount_markers(): void
    {
        $builder = new SearchQueryBuilder;

        $queries = $builder->build([
            'name_en' => 'Pantene 1000 ml Anti-Hair Fall Shampoo 046',
            'name_ar' => 'غارنييه اشقر 7 % 15',
        ]);

        $this->assertSame('Pantene 1000 ml Anti-Hair Fall Shampoo', $queries['web'][0]['query']);
        $this->assertSame('غارنييه اشقر 7', $queries['web'][1]['query']);

        $arabicDiscount = $builder->build(['name_ar' => 'فاتيكا شامبو 400مل مووف روز مارى %15خصم']);
        $this->assertSame('فاتيكا شامبو 400مل مووف روز مارى', $arabicDiscount['web'][0]['query']);

        $percentMiddle = $builder->build(['name_ar' => 'صن سيلك 600 مل 20%عرض اصفر']);
        $this->assertSame('صن سيلك 600 مل اصفر', $percentMiddle['web'][0]['query']);
    }

    public function test_it_keeps_explicit_shade_numbers_and_size_tokens(): void
    {
        $builder = new SearchQueryBuilder;

        $queries = $builder->build([
            'name_en' => 'SHEGLAM Eyeliner Shade 6541',
            'size' => '5 ml',
        ]);

        $this->assertSame('SHEGLAM Eyeliner Shade 6541 5 ml', $queries['web'][0]['query']);
    }

    public function test_barcode_is_used_first_for_web_search_but_not_for_images(): void
    {
        config([
            'snapcode.serper.max_web_queries' => 2,
            'snapcode.serper.max_image_queries' => 1,
        ]);

        $builder = new SearchQueryBuilder;

        $queries = $builder->build([
            'barcode' => '3560070791460',
            'brand' => 'Carrefour',
            'name_en' => 'Mouthwash',
        ]);

        $this->assertSame('barcode', $queries['web'][0]['source']);
        $this->assertSame('3560070791460', $queries['web'][0]['query']);
        $this->assertSame('Carrefour Mouthwash', $queries['web'][1]['query']);

        $this->assertCount(1, $queries['image']);
        $this->assertSame('Carrefour Mouthwash', $queries['image'][0]['query']);
    }

    public function test_it_builds_a_query_from_brand_and_size_when_names_are_missing(): void
    {
        $builder = new SearchQueryBuilder;

        $queries = $builder->build([
            'brand' => 'Sunsilk',
            'size' => '360 ml',
        ]);

        $this->assertSame('Sunsilk 360 ml', $queries['web'][0]['query']);
    }
}
