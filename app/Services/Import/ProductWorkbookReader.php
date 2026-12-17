<?php

namespace App\Services\Import;

use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ProductWorkbookReader
{
    /**
     * Read the first worksheet of an Excel/CSV workbook into plain text values.
     *
     * Row 1 is treated as the header row and skipped. Values keep their raw
     * text form (IDs, SKUs, prices, leading zeros) so they can be stored in
     * original_data and exported back unchanged.
     *
     * @return array{
     *     headers: array<int, string>,
     *     rows: array<int, array{row_number: int, values: array<string, string|null>}>,
     *     preview: array<int, array{row_number: int, values: array<string, string|null>}>,
     *     total_rows: int
     * }
     */
    public function read(string $absolutePath, int $previewRows = 20): array
    {
        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            throw ValidationException::withMessages([
                'file' => ['الملف مش موجود أو مش مقروء. ارفعه تاني.'],
            ]);
        }

        try {
            $reader = IOFactory::createReaderForFile($absolutePath);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($absolutePath);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                'file' => ['مش قادرين نقرأ الملف. اتأكد إنه ملف Excel (xlsx/xls) أو CSV صالح.'],
            ]);
        }

        try {
            $sheet = $spreadsheet->getSheet(0);
            $highestRow = $sheet->getHighestDataRow();
            $highestColumn = $sheet->getHighestDataColumn();
            $highestColumnIndex = Coordinate::columnIndexFromString($highestColumn);

            $headers = [];
            for ($column = 1; $column <= $highestColumnIndex; $column++) {
                $text = $this->cellText($sheet->getCell([$column, 1])->getValue());
                $header = $text !== null ? trim($text) : '';
                if ($header === '') {
                    continue;
                }

                // Make duplicate header names unique so values are not lost.
                $unique = $header;
                $suffix = 2;
                while (in_array($unique, $headers, true)) {
                    $unique = $header.' ('.$suffix.')';
                    $suffix++;
                }

                $headers[$column] = $unique;
            }

            if ($headers === []) {
                throw ValidationException::withMessages([
                    'file' => ['الملف مفيهوش صف عناوين (الصف الأول فاضي).'],
                ]);
            }

            $rows = [];
            $preview = [];
            $previewLimit = max(0, $previewRows);

            for ($rowNumber = 2; $rowNumber <= $highestRow; $rowNumber++) {
                $values = [];
                $hasValue = false;

                foreach ($headers as $column => $header) {
                    $text = $this->cellText($sheet->getCell([$column, $rowNumber])->getValue());
                    $values[$header] = $text;

                    if ($text !== null && trim($text) !== '') {
                        $hasValue = true;
                    }
                }

                if (! $hasValue) {
                    continue;
                }

                $row = ['row_number' => $rowNumber, 'values' => $values];
                $rows[] = $row;

                if (count($preview) < $previewLimit) {
                    $preview[] = $row;
                }
            }

            return [
                'headers' => array_values($headers),
                'rows' => $rows,
                'preview' => $preview,
                'total_rows' => count($rows),
            ];
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function cellText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (floor($value) === $value && abs($value) < 1e15) {
                return sprintf('%.0f', $value);
            }

            return rtrim(rtrim(number_format($value, 10, '.', ''), '0'), '.');
        }

        if (is_string($value)) {
            return $value === '' ? null : $value;
        }

        return null;
    }
}
