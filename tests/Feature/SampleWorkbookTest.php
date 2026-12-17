<?php

namespace Tests\Feature;

use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class SampleWorkbookTest extends TestCase
{
    public function test_sample_workbook_matches_expected_structure(): void
    {
        $path = storage_path('samples/DRAFTTTTTT_omar_22.xlsx');

        if (! is_file($path)) {
            $this->markTestSkipped('Sample workbook is missing from storage/samples.');
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);

        $this->assertSame(2, $spreadsheet->getSheetCount());

        $sheet = $spreadsheet->getSheet(0);
        $this->assertSame('Sheet1', $sheet->getTitle());
        $this->assertSame(718, $sheet->getHighestDataRow());
        $this->assertSame('AM', $sheet->getHighestDataColumn());

        $headers = $sheet->rangeToArray('A1:AM1')[0];
        $expected = [
            'productid', 'sku', 'name_en', 'name_ar', 'name_chin',
            'description_en', 'description_ar', 'description_chin',
            'short_description_en', 'short_description_ar',
            'productavail', 'quantity', 'price', 'sale_price', 'has_sale',
            'measurement_unit', 'minimumproductquant', 'maximumproductquant',
            'maximumproductquantityperday', 'orderedquantity', 'productcashbackvalue',
            'productindex', 'deliverydatetext', 'quantavailtype', 'productshippingfees',
            'cost_price', 'vendorname', 'vendorphone', 'vendorproviderid',
            'productcanrate', 'isrequiredsubscription', 'is_unify_variants_quantity',
            'prodaffpercentprofit', 'lastquantityadded', 'tags', 'refcollectionid',
            'collectionname', 'MainImageLink', 'productsitelink',
        ];

        $this->assertSame($expected, $headers);
        $this->assertNotContains('barcode', array_map('strtolower', $headers));
        $this->assertCount(39, $headers);
    }
}
