<?php

namespace App\Jobs;

use App\Exceptions\ExternalApiException;
use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\Ai\ProductTextGenerator;
use App\Services\Ai\ProductVisionVerifier;
use App\Services\Images\ProductImageService;
use App\Services\Import\ImportBatchService;
use App\Services\Search\BarcodeValidator;
use App\Services\Search\ProductSearchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProcessProductJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * External HTTP retries happen inside each client. Multiple job attempts
     * are reserved for rate-limit releases (see releaseForRateLimit()).
     */
    public int $tries = 20;

    /** rembg can take several minutes per image on CPU. */
    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    public function __construct(public int $productId) {}

    public function handle(
        ProductSearchService $search,
        ProductImageService $images,
        ProductVisionVerifier $vision,
        ProductTextGenerator $text,
        ImportBatchService $batches,
        BarcodeValidator $barcodes,
    ): void {
        $product = Product::find($this->productId);
        if ($product === null) {
            return;
        }

        $batchId = $product->import_batch_id !== null ? (int) $product->import_batch_id : null;
        $batch = $batchId !== null ? ImportBatch::find($batchId) : null;

        // Paused/completed/failed batches do not process queued jobs. Resume
        // re-dispatches the products that are still pending.
        if ($batch !== null && ! in_array($batch->status, [
            ImportBatch::STATUS_QUEUED,
            ImportBatch::STATUS_RUNNING,
        ], true)) {
            return;
        }

        $lock = Cache::lock('snapcode:process-product:'.$product->id, 3600);
        if (! $lock->get()) {
            return;
        }

        try {
            $product->refresh();

            if (! in_array($product->status, [Product::STATUS_PENDING, Product::STATUS_PROCESSING], true)) {
                return;
            }

            if ($batch !== null) {
                ImportBatch::query()
                    ->whereKey($batch->id)
                    ->where('status', ImportBatch::STATUS_QUEUED)
                    ->update(['status' => ImportBatch::STATUS_RUNNING, 'started_at' => now()]);
            }

            $product->status = Product::STATUS_PROCESSING;
            $product->error_message = null;
            $product->is_api_error = false;
            $product->save();

            $this->process($product, $search, $images, $vision, $text, $barcodes);
        } catch (Throwable $e) {
            Log::error('Bulk product processing crashed', [
                'product_id' => $this->productId,
                'error' => $e->getMessage(),
            ]);

            $fresh = Product::find($this->productId);
            if ($fresh !== null && $fresh->status !== Product::STATUS_APPROVED) {
                $fresh->status = Product::STATUS_FAILED;
                $fresh->is_api_error = false;
                $fresh->error_message = mb_substr('Processing failed: '.$e->getMessage(), 0, 2000);
                $fresh->processed_at = now();
                $fresh->save();
            }
        } finally {
            $lock->release();

            if ($batchId !== null) {
                $freshBatch = ImportBatch::find($batchId);
                if ($freshBatch !== null) {
                    $batches->refreshProgress($freshBatch);
                }
            }
        }
    }

    /**
     * Called by the queue worker when the job fails after exhausting retries
     * (e.g. a timeout kill). Marks the product failed so the batch can finish.
     */
    public function failed(?Throwable $e): void
    {
        $product = Product::find($this->productId);
        if ($product === null) {
            return;
        }

        if ($product->status !== Product::STATUS_APPROVED) {
            $product->status = Product::STATUS_FAILED;
            $product->is_api_error = false;
            $product->error_message = mb_substr('Processing failed: '.($e?->getMessage() ?? 'job failed'), 0, 2000);
            $product->processed_at = now();
            $product->save();
        }

        if ($product->import_batch_id !== null) {
            $batch = ImportBatch::find($product->import_batch_id);
            if ($batch !== null) {
                app(ImportBatchService::class)->refreshProgress($batch);
            }
        }
    }

    private function process(
        Product $product,
        ProductSearchService $search,
        ProductImageService $images,
        ProductVisionVerifier $vision,
        ProductTextGenerator $text,
        BarcodeValidator $barcodes,
    ): void {
        $input = [
            'barcode' => null,
            'name_en' => $product->name_en,
            'name_ar' => $product->name_ar,
            'brand' => $product->brand,
            'size' => $product->size,
            'shade' => $product->variant,
        ];

        $notes = [];
        $rawBarcode = trim((string) $product->barcode);

        if ($rawBarcode !== '') {
            $normalized = $barcodes->normalize($rawBarcode);

            if ($normalized !== null && $barcodes->isValid($normalized)) {
                $input['barcode'] = $normalized;
            } else {
                $notes[] = 'Barcode invalid; ignored and searched by name.';
            }
        }

        if ($input['barcode'] === null
            && trim((string) $input['name_en']) === ''
            && trim((string) $input['name_ar']) === '') {
            $product->status = Product::STATUS_NEEDS_REVIEW;
            $product->needs_review_reason = $this->appendNotes($product->needs_review_reason, array_merge($notes, [
                'No product name or valid barcode to search.',
            ]));
            $product->processed_at = now();
            $product->save();

            return;
        }

        // 1) Barcode lookup (exact match) then Serper web + image search.
        // Rate limits raise out of searchExisting so the job can be released
        // with a backoff instead of marking the product failed.
        try {
            $search->searchExisting($product, $input, true);
        } catch (ExternalApiException $e) {
            if ($this->isRateLimit($e) && $this->releaseForRateLimit($e)) {
                return;
            }

            $product->refresh();
            $product->status = Product::STATUS_FAILED;
            $product->is_api_error = true;
            $product->error_message = $this->externalNote($e);
            $product->needs_review_reason = $this->appendNotes($product->needs_review_reason, array_merge($notes, [
                $this->isRateLimit($e)
                    ? 'Search failed: provider rate limit retries exhausted.'
                    : 'Search failed: '.$this->externalNote($e),
            ]));
            $product->processed_at = now();
            $product->save();

            return;
        }

        $product->refresh();

        // No results or a search API error: keep the outcome and stop here.
        // Existing sheet data is never overwritten or invented. Notes (e.g. an
        // ignored invalid barcode) are persisted once the pipeline ends so the
        // image step cannot overwrite them.
        if (in_array($product->status, [Product::STATUS_NOT_FOUND, Product::STATUS_FAILED], true)) {
            if ($notes !== []) {
                $product->needs_review_reason = $this->appendNotes($product->needs_review_reason, $notes);
            }
            $product->processed_at = now();
            $product->save();

            return;
        }

        // 2) Process candidate images when there are any candidates to try.
        $hasCandidates = $product->images()
            ->whereIn('status', [ProductImage::STATUS_CANDIDATE, ProductImage::STATUS_FAILED])
            ->exists();

        if ($hasCandidates) {
            try {
                $images->process($product);
            } catch (Throwable $e) {
                Log::warning('Bulk product image processing failed', [
                    'product_id' => $product->id,
                    'error' => $e->getMessage(),
                ]);
                $product->refresh();
                $product->needs_review_reason = $this->appendNotes($product->needs_review_reason, array_merge($notes, [
                    'Image processing error: '.mb_substr($e->getMessage(), 0, 120),
                ]));
                $product->save();
            }

            $product->refresh();
        }

        // 3) Vision verification + text generation (Gemini). Missing key or
        // API errors never lose the search/image results: the product stays
        // needs_review with a clear note. Rate limits release the job.
        $hasGeminiKey = trim((string) config('snapcode.gemini.api_key', '')) !== '';

        if (! $hasGeminiKey) {
            $notes = ['AI steps skipped: Gemini API key is not configured.'];
        } else {
            $processedImages = $product->images()
                ->whereIn('status', [ProductImage::STATUS_PROCESSED, ProductImage::STATUS_VERIFIED])
                ->count();

            if ($processedImages > 0) {
                try {
                    $vision->verify($product);
                } catch (ValidationException $e) {
                    $notes[] = 'Vision check skipped: '.$this->validationNote($e);
                } catch (ExternalApiException $e) {
                    if ($this->isRateLimit($e) && $this->releaseForRateLimit($e)) {
                        return;
                    }

                    $notes[] = 'Vision check failed: '.$this->externalNote($e);
                    $product->is_api_error = true;
                    $product->error_message = $this->externalNote($e);
                    $product->save();
                    Log::warning('Bulk vision check failed', [
                        'product_id' => $product->id,
                        'type' => $e->type,
                        'error' => $e->getMessage(),
                    ]);
                }

                $product->refresh();
            }

            $hasTextInput = $product->sources()->exists()
                || trim((string) $product->name_en) !== ''
                || trim((string) $product->name_ar) !== ''
                || trim((string) $product->brand) !== '';

            if ($hasTextInput) {
                try {
                    $text->generate($product);
                } catch (ValidationException $e) {
                    $notes[] = 'Text generation skipped: '.$this->validationNote($e);
                } catch (ExternalApiException $e) {
                    if ($this->isRateLimit($e) && $this->releaseForRateLimit($e)) {
                        return;
                    }

                    $notes[] = 'Text generation failed: '.$this->externalNote($e);
                    $product->is_api_error = true;
                    $product->error_message = $this->externalNote($e);
                    $product->save();
                    Log::warning('Bulk text generation failed', [
                        'product_id' => $product->id,
                        'type' => $e->type,
                        'error' => $e->getMessage(),
                    ]);
                }

                $product->refresh();
            }
        }

        if ($notes !== []) {
            $product->needs_review_reason = $this->appendNotes($product->needs_review_reason, $notes);
        }

        if (! in_array($product->status, [Product::STATUS_NOT_FOUND, Product::STATUS_FAILED], true)) {
            $product->status = Product::STATUS_NEEDS_REVIEW;
        }

        $product->processed_at = now();
        $product->save();

        Log::info('Bulk product processed', [
            'product_id' => $product->id,
            'status' => $product->status,
            'confidence' => $product->confidence,
            'images' => $product->images()->whereIn('status', [
                ProductImage::STATUS_PROCESSED,
                ProductImage::STATUS_VERIFIED,
            ])->count(),
        ]);
    }

    private function isRateLimit(ExternalApiException $e): bool
    {
        return in_array($e->type, [
            ExternalApiException::TYPE_LOCAL_RATE_LIMIT,
            ExternalApiException::TYPE_RATE_LIMITED,
        ], true);
    }

    /**
     * Release the job back onto the queue with a backoff when a provider rate
     * limit is hit. Returns false when retries are exhausted (or no worker
     * context exists) so the caller marks the product failed.
     */
    private function releaseForRateLimit(ExternalApiException $e): bool
    {
        if ($this->job === null) {
            return false;
        }

        $maxAttempts = max(2, (int) config('snapcode.imports.max_rate_limit_releases', 11));
        $attempt = $this->attempts();

        if ($attempt >= $maxAttempts) {
            return false;
        }

        $retryAfter = $e->retryAfter;
        $delay = is_int($retryAfter) && $retryAfter > 0
            ? min(300, $retryAfter)
            : max(1, (int) config('snapcode.imports.rate_limit_delay', 15));

        $this->release($delay);

        Log::info('Bulk product job released for rate limit', [
            'product_id' => $this->productId,
            'provider' => $e->provider,
            'type' => $e->type,
            'delay' => $delay,
            'attempt' => $attempt,
        ]);

        return true;
    }

    /**
     * @param  array<int, string>  $notes
     */
    private function appendNotes(?string $existing, array $notes): string
    {
        $text = trim((string) $existing);

        foreach ($notes as $note) {
            $note = trim($note);
            if ($note === '' || str_contains($text, $note)) {
                continue;
            }

            $text = $text === '' ? $note : $text.' '.$note;
        }

        return mb_substr($text, 0, 255);
    }

    private function validationNote(ValidationException $e): string
    {
        $first = collect($e->errors())->flatten()->first();

        return mb_substr(is_string($first) ? $first : $e->getMessage(), 0, 150);
    }

    private function externalNote(ExternalApiException $e): string
    {
        return mb_substr(sprintf('%s (%s)', $e->type, $e->getMessage()), 0, 150);
    }
}
