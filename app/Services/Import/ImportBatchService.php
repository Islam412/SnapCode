<?php

namespace App\Services\Import;

use App\Jobs\ProcessProductJob;
use App\Models\ApiUsage;
use App\Models\ImportBatch;
use App\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ImportBatchService
{
    public function __construct(
        private readonly ProductWorkbookReader $workbook,
        private readonly ImportColumnMapper $mapper,
    ) {}

    /**
     * Store the uploaded workbook, parse headers/preview, auto-detect the
     * column mapping and create an "uploaded" batch ready to start.
     */
    public function createFromUpload(UploadedFile $file): ImportBatch
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());

        if (! in_array($extension, ['xlsx', 'xls', 'csv'], true)) {
            throw ValidationException::withMessages([
                'file' => ['صيغة الملف غير مدعومة. ارفع ملف Excel بصيغة xlsx أو xls أو csv.'],
            ]);
        }

        $disk = Storage::disk('local');
        $storedPath = $file->storeAs('imports', Str::uuid()->toString().'.'.$extension, 'local');

        if (! is_string($storedPath) || $storedPath === '') {
            throw ValidationException::withMessages([
                'file' => ['مش قادرين نحفظ الملف المرفوع. جرّب تاني.'],
            ]);
        }

        try {
            $parsed = $this->workbook->read($disk->path($storedPath), $this->previewRows());
        } catch (ValidationException $e) {
            $disk->delete($storedPath);
            throw $e;
        } catch (\Throwable) {
            $disk->delete($storedPath);

            throw ValidationException::withMessages([
                'file' => ['مش قادرين نقرأ الملف. اتأكد إنه ملف Excel (xlsx/xls) أو CSV صالح.'],
            ]);
        }

        if ($parsed['total_rows'] === 0) {
            $disk->delete($storedPath);

            throw ValidationException::withMessages([
                'file' => ['الملف مفيهوش صفوف بيانات (فيه صف العناوين بس).'],
            ]);
        }

        $batch = ImportBatch::create([
            'original_filename' => $file->getClientOriginalName(),
            'stored_path' => $storedPath,
            'total_rows' => $parsed['total_rows'],
            'selected_rows' => 0,
            'status' => ImportBatch::STATUS_UPLOADED,
            'column_mapping' => $this->mapper->autoMap($parsed['headers']),
            'options' => [
                'headers' => $parsed['headers'],
                'preview' => $parsed['preview'],
            ],
        ]);

        Log::info('Import batch uploaded', [
            'batch_id' => $batch->id,
            'filename' => $batch->original_filename,
            'total_rows' => $batch->total_rows,
        ]);

        return $batch;
    }

    /**
     * Persist a user-adjusted column mapping while the batch is not started.
     *
     * @param  array<string, mixed>  $mapping
     */
    public function updateMapping(ImportBatch $batch, array $mapping): ImportBatch
    {
        if ($batch->status !== ImportBatch::STATUS_UPLOADED) {
            throw ValidationException::withMessages([
                'column_mapping' => ['مش ممكن تعديل ربط الأعمدة بعد بدء معالجة الدفعة.'],
            ]);
        }

        $headers = $this->headers($batch);
        $batch->column_mapping = $this->mapper->normalizeMapping(
            array_merge($batch->column_mapping ?? [], $mapping),
            $headers
        );
        $batch->save();

        return $batch->fresh();
    }

    /**
     * Create products for the selected rows (first N rows or specific sheet
     * row numbers) and dispatch one queued job per product.
     *
     * @param  array{column_mapping?: array<string, mixed>, limit?: int|null, row_numbers?: array<int, int>|null}  $data
     */
    public function start(ImportBatch $batch, array $data): ImportBatch
    {
        $batch->refresh();

        if ($batch->status !== ImportBatch::STATUS_UPLOADED) {
            throw ValidationException::withMessages([
                'batch' => ['الدفعة دي اتبدأت بالفعل أو خلصت. ارفع الملف من جديد لو محتاج تعيد المعالجة.'],
            ]);
        }

        $headers = $this->headers($batch);
        $mapping = $this->mapper->normalizeMapping(
            array_merge($batch->column_mapping ?? $this->mapper->autoMap($headers), $data['column_mapping'] ?? []),
            $headers
        );

        $disk = Storage::disk('local');
        if (! $disk->exists($batch->stored_path)) {
            throw ValidationException::withMessages([
                'batch' => ['ملف الدفعة مش موجود على السيرفر. ارفع الملف تاني.'],
            ]);
        }

        $parsed = $this->workbook->read($disk->path($batch->stored_path), 0);
        $rows = $parsed['rows'];
        $totalRows = (int) $parsed['total_rows'];

        if ($rows === []) {
            throw ValidationException::withMessages([
                'batch' => ['الملف مفيهوش صفوف بيانات.'],
            ]);
        }

        $selectedRows = $this->selectRows($rows, $data);
        $createdProducts = [];

        DB::transaction(function () use ($batch, $data, $headers, $mapping, $rows, $selectedRows, $totalRows, &$createdProducts): void {
            $locked = ImportBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ImportBatch::STATUS_UPLOADED) {
                throw ValidationException::withMessages([
                    'batch' => ['الدفعة دي اتبدأت بالفعل أو خلصت.'],
                ]);
            }

            $fileSkuCounts = $this->fileSkuCounts($rows, $mapping);
            $existingSkuCounts = $this->existingSkuCounts($locked, array_keys($fileSkuCounts));

            $existing = Product::query()
                ->where('import_batch_id', $locked->id)
                ->get()
                ->keyBy('row_number');

            foreach ($selectedRows as $row) {
                $rowNumber = (int) $row['row_number'];

                if ($existing->has($rowNumber)) {
                    $product = $existing->get($rowNumber);
                } else {
                    $attributes = $this->mapper->rowToProductAttributes($row['values'], $mapping);
                    $sku = $attributes['sku'] ?? null;
                    $duplicate = false;

                    if (is_string($sku) && $sku !== '') {
                        $total = ($fileSkuCounts[$sku] ?? 0) + ($existingSkuCounts[$sku] ?? 0);
                        $duplicate = $total > 1;
                    }

                    $product = Product::create(array_merge($attributes, [
                        'import_batch_id' => $locked->id,
                        'row_number' => $rowNumber,
                        'duplicate_sku' => $duplicate,
                        'original_data' => $row['values'],
                    ]));
                }

                $createdProducts[] = $product;
            }

            // Flag other existing products sharing a duplicated SKU as well so
            // duplicates are never merged or approved silently.
            $duplicatedSkus = [];
            foreach ($fileSkuCounts as $sku => $count) {
                if ($count > 1 || isset($existingSkuCounts[$sku])) {
                    $duplicatedSkus[] = $sku;
                }
            }
            foreach ($existingSkuCounts as $sku => $count) {
                if ($count > 0) {
                    $duplicatedSkus[] = $sku;
                }
            }
            $duplicatedSkus = array_values(array_unique($duplicatedSkus));

            if ($duplicatedSkus !== []) {
                Product::query()
                    ->where(function ($query) use ($locked): void {
                        $query->whereNull('import_batch_id')
                            ->orWhere('import_batch_id', '!=', $locked->id);
                    })
                    ->whereIn('sku', $duplicatedSkus)
                    ->update(['duplicate_sku' => true]);
            }

            $locked->column_mapping = $mapping;
            $locked->options = array_merge($locked->options ?? [], [
                'headers' => $headers,
                'start' => [
                    'limit' => $data['limit'] ?? null,
                    'row_numbers' => $data['row_numbers'] ?? null,
                ],
            ]);
            $locked->total_rows = $totalRows;
            $locked->selected_rows = count($createdProducts);
            $locked->processed_rows = 0;
            $locked->approved_rows = 0;
            $locked->needs_review_rows = 0;
            $locked->failed_rows = 0;
            $locked->status = ImportBatch::STATUS_QUEUED;
            $locked->started_at = now();
            $locked->paused_at = null;
            $locked->finished_at = null;
            $locked->save();
        });

        foreach ($createdProducts as $product) {
            if (in_array($product->status, [Product::STATUS_PENDING, Product::STATUS_PROCESSING], true)) {
                ProcessProductJob::dispatch((int) $product->id);
            }
        }

        $batch->refresh();
        $this->refreshProgress($batch);

        return $batch->fresh();
    }

    public function pause(ImportBatch $batch): ImportBatch
    {
        $batch->refresh();

        if (! in_array($batch->status, [
            ImportBatch::STATUS_QUEUED,
            ImportBatch::STATUS_RUNNING,
            ImportBatch::STATUS_PAUSED,
        ], true)) {
            throw ValidationException::withMessages([
                'batch' => ['مش ممكن إيقاف الدفعة دي مؤقتًا في حالتها الحالية.'],
            ]);
        }

        if ($batch->status !== ImportBatch::STATUS_PAUSED) {
            $batch->status = ImportBatch::STATUS_PAUSED;
            $batch->paused_at = now();
            $batch->save();

            Log::info('Import batch paused', ['batch_id' => $batch->id]);
        }

        return $batch->fresh();
    }

    public function resume(ImportBatch $batch): ImportBatch
    {
        $batch->refresh();

        if ($batch->status !== ImportBatch::STATUS_PAUSED) {
            throw ValidationException::withMessages([
                'batch' => ['الدفعة دي مش موقوفة مؤقتًا عشان نستكملها.'],
            ]);
        }

        $batch->status = ImportBatch::STATUS_QUEUED;
        $batch->paused_at = null;
        $batch->save();

        $ids = Product::query()
            ->where('import_batch_id', $batch->id)
            ->whereIn('status', [Product::STATUS_PENDING, Product::STATUS_PROCESSING])
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            ProcessProductJob::dispatch((int) $id);
        }

        $batch->refresh();
        $this->refreshProgress($batch);

        Log::info('Import batch resumed', ['batch_id' => $batch->id, 'dispatched' => $ids->count()]);

        return $batch->fresh();
    }

    /**
     * Recompute the persisted batch counters from the products table. Marks
     * the batch completed once every selected product reached a final state.
     */
    public function refreshProgress(ImportBatch $batch): void
    {
        DB::transaction(function () use ($batch): void {
            $locked = ImportBatch::query()->whereKey($batch->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $counts = $this->statusCounts($locked);
            $pending = $counts[Product::STATUS_PENDING] ?? 0;
            $processing = $counts[Product::STATUS_PROCESSING] ?? 0;
            $needsReview = $counts[Product::STATUS_NEEDS_REVIEW] ?? 0;
            $approved = $counts[Product::STATUS_APPROVED] ?? 0;
            $notFound = $counts[Product::STATUS_NOT_FOUND] ?? 0;
            $failed = $counts[Product::STATUS_FAILED] ?? 0;
            $done = $needsReview + $approved + $notFound + $failed;

            if ((int) $locked->selected_rows === 0) {
                $totalProducts = array_sum($counts);
                if ($totalProducts > 0) {
                    $locked->selected_rows = $totalProducts;
                }
            }

            $locked->processed_rows = $done;
            $locked->approved_rows = $approved;
            $locked->needs_review_rows = $needsReview;
            $locked->failed_rows = $failed;

            if (in_array($locked->status, [ImportBatch::STATUS_QUEUED, ImportBatch::STATUS_RUNNING], true)
                && $locked->selected_rows > 0
                && $pending === 0
                && $processing === 0
                && $done >= $locked->selected_rows) {
                $locked->status = ImportBatch::STATUS_COMPLETED;
                $locked->finished_at = now();
            }

            $locked->save();
        }, 3);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(int $limit = 30): array
    {
        return ImportBatch::query()
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(fn (ImportBatch $batch) => $this->payload($batch, false, false))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(ImportBatch $batch, bool $withPreview = true, bool $withRecentProducts = true): array
    {
        $batch->refresh();

        $options = $batch->options ?? [];
        $headers = $options['headers'] ?? [];
        $mapping = $batch->column_mapping ?? $this->mapper->autoMap($headers);
        $counts = $this->statusCounts($batch);

        $pending = $counts[Product::STATUS_PENDING] ?? 0;
        $processing = $counts[Product::STATUS_PROCESSING] ?? 0;
        $needsReview = $counts[Product::STATUS_NEEDS_REVIEW] ?? 0;
        $approved = $counts[Product::STATUS_APPROVED] ?? 0;
        $notFound = $counts[Product::STATUS_NOT_FOUND] ?? 0;
        $failed = $counts[Product::STATUS_FAILED] ?? 0;
        $done = $needsReview + $approved + $notFound + $failed;
        $selected = (int) $batch->selected_rows;
        $percent = $selected > 0 ? round(min(100, ($done / $selected) * 100), 1) : 0.0;

        $usage = ApiUsage::query()
            ->where('import_batch_id', $batch->id)
            ->selectRaw('COALESCE(SUM(request_count), 0) as calls, COALESCE(SUM(estimated_cost_usd), 0) as cost, COUNT(*) as records')
            ->first();

        $payload = [
            'id' => $batch->id,
            'original_filename' => $batch->original_filename,
            'status' => $batch->status,
            'total_rows' => (int) $batch->total_rows,
            'selected_rows' => $selected,
            'processed_rows' => $done,
            'approved_rows' => $approved,
            'needs_review_rows' => $needsReview,
            'failed_rows' => $failed,
            'column_mapping' => $mapping,
            'mapping_targets' => collect(ImportColumnMapper::TARGETS)
                ->map(fn (array $definition, string $target) => ['target' => $target, 'label' => $definition['label']])
                ->values()
                ->all(),
            'progress' => [
                'total_rows' => (int) $batch->total_rows,
                'selected_rows' => $selected,
                'done' => $done,
                'pending' => $pending,
                'processing' => $processing,
                'needs_review' => $needsReview,
                'approved' => $approved,
                'not_found' => $notFound,
                'failed' => $failed,
                'percent' => $percent,
                'estimated_api_calls' => (int) ($usage->calls ?? 0),
                'estimated_cost_usd' => round((float) ($usage->cost ?? 0), 6),
                'api_usage_records' => (int) ($usage->records ?? 0),
            ],
            'started_at' => $batch->started_at?->toIso8601String(),
            'paused_at' => $batch->paused_at?->toIso8601String(),
            'finished_at' => $batch->finished_at?->toIso8601String(),
            'created_at' => $batch->created_at?->toIso8601String(),
            'updated_at' => $batch->updated_at?->toIso8601String(),
        ];

        if ($withPreview) {
            $payload['headers'] = $headers;
            $payload['preview'] = $options['preview'] ?? [];
            $payload['start_options'] = $options['start'] ?? null;
        }

        if ($withRecentProducts) {
            $payload['recent_products'] = Product::query()
                ->where('import_batch_id', $batch->id)
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->limit(8)
                ->get()
                ->map(fn (Product $product) => [
                    'id' => $product->id,
                    'row_number' => $product->row_number,
                    'sku' => $product->sku,
                    'name_en' => $product->name_en,
                    'name_ar' => $product->name_ar,
                    'status' => $product->status,
                    'confidence' => $product->confidence,
                    'needs_review_reason' => $product->needs_review_reason,
                ])
                ->all();
        }

        return $payload;
    }

    /**
     * @return array<int, string>
     */
    private function headers(ImportBatch $batch): array
    {
        $headers = $batch->options['headers'] ?? [];

        if (! is_array($headers) || $headers === []) {
            throw ValidationException::withMessages([
                'batch' => ['عناوين الأعمدة مش موجودة في الدفعة. ارفع الملف تاني.'],
            ]);
        }

        return array_values(array_map('strval', $headers));
    }

    private function previewRows(): int
    {
        return max(1, (int) config('snapcode.imports.preview_rows', 20));
    }

    /**
     * @param  array<int, array{row_number: int, values: array<string, string|null>}>  $rows
     * @param  array{limit?: int|null, row_numbers?: array<int, int>|null}  $data
     * @return array<int, array{row_number: int, values: array<string, string|null>}>
     */
    private function selectRows(array $rows, array $data): array
    {
        $rowNumbers = $data['row_numbers'] ?? null;

        if (is_array($rowNumbers) && $rowNumbers !== []) {
            $wanted = array_values(array_unique(array_map('intval', $rowNumbers)));
            $byNumber = [];
            foreach ($rows as $row) {
                $byNumber[(int) $row['row_number']] = $row;
            }

            $missing = array_values(array_filter($wanted, fn (int $number) => ! isset($byNumber[$number])));
            if ($missing !== []) {
                throw ValidationException::withMessages([
                    'row_numbers' => ['أرقام صفوف مش موجودة في الملف: '.implode(', ', array_slice($missing, 0, 10))],
                ]);
            }

            $selected = [];
            foreach ($rows as $row) {
                if (in_array((int) $row['row_number'], $wanted, true)) {
                    $selected[] = $row;
                }
            }

            if ($selected === []) {
                throw ValidationException::withMessages([
                    'row_numbers' => ['اختار صف واحد على الأقل.'],
                ]);
            }

            return $selected;
        }

        $limit = $data['limit'] ?? null;
        if ($limit !== null) {
            $limit = (int) $limit;
            if ($limit < 1 || $limit > count($rows)) {
                throw ValidationException::withMessages([
                    'limit' => [sprintf('عدد الصفوف لازم يكون بين 1 و %d.', count($rows))],
                ]);
            }

            return array_slice($rows, 0, $limit);
        }

        return $rows;
    }

    /**
     * @param  array<int, array{row_number: int, values: array<string, string|null>}>  $rows
     * @param  array<string, string|null>  $mapping
     * @return array<string, int>
     */
    private function fileSkuCounts(array $rows, array $mapping): array
    {
        $header = $mapping['sku'] ?? null;
        if ($header === null) {
            return [];
        }

        $counts = [];
        foreach ($rows as $row) {
            $sku = trim((string) ($row['values'][$header] ?? ''));
            if ($sku !== '') {
                $counts[$sku] = ($counts[$sku] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * @param  array<int, string>  $skus
     * @return array<string, int>
     */
    private function existingSkuCounts(ImportBatch $batch, array $skus): array
    {
        if ($skus === []) {
            return [];
        }

        return Product::query()
            ->where(function ($query) use ($batch): void {
                $query->whereNull('import_batch_id')
                    ->orWhere('import_batch_id', '!=', $batch->id);
            })
            ->whereIn('sku', $skus)
            ->selectRaw('sku, COUNT(*) as total')
            ->groupBy('sku')
            ->pluck('total', 'sku')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(ImportBatch $batch): array
    {
        return Product::query()
            ->where('import_batch_id', $batch->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total)
            ->all();
    }
}
