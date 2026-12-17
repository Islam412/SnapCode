<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Services\Import\ImportBatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ImportController extends Controller
{
    public function __construct(private readonly ImportBatchService $imports) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'data' => $this->imports->list(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $maxKb = max(1024, (int) config('snapcode.imports.max_file_kb', 51200));

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.$maxKb],
        ], [
            'file.required' => 'اختار ملف Excel أولًا.',
            'file.file' => 'الملف مش مرفوع صح. جرّب تاني.',
            'file.max' => sprintf('حجم الملف أكبر من الحد المسموح (%d ميجابايت).', (int) floor($maxKb / 1024)),
        ]);

        $batch = $this->imports->createFromUpload($validated['file']);

        return response()->json(
            $this->imports->payload($batch) + ['message' => 'تم رفع الملف وقراءة المعاينة.'],
            201
        );
    }

    public function show(ImportBatch $batch): JsonResponse
    {
        return response()->json($this->imports->payload($batch));
    }

    public function update(Request $request, ImportBatch $batch): JsonResponse
    {
        $validated = $request->validate([
            'column_mapping' => ['required', 'array'],
        ], [
            'column_mapping.required' => 'ابعت ربط الأعمدة.',
            'column_mapping.array' => 'ربط الأعمدة لازم يكون قائمة.',
        ]);

        $batch = $this->imports->updateMapping($batch, $validated['column_mapping']);

        return response()->json(
            $this->imports->payload($batch) + ['message' => 'تم حفظ ربط الأعمدة.']
        );
    }

    public function start(Request $request, ImportBatch $batch): JsonResponse
    {
        $validated = $request->validate([
            'column_mapping' => ['nullable', 'array'],
            'limit' => ['nullable', 'integer', 'min:1'],
            'row_numbers' => ['nullable', 'array', 'min:1'],
            'row_numbers.*' => ['integer', 'min:1'],
        ], [
            'limit.integer' => 'عدد الصفوف لازم يكون رقم صحيح.',
            'limit.min' => 'عدد الصفوف لازم يكون 1 على الأقل.',
            'row_numbers.*.integer' => 'أرقام الصفوف لازم تكون أرقام صحيحة.',
        ]);

        $batch = $this->imports->start($batch, $validated);

        return response()->json(
            $this->imports->payload($batch) + ['message' => 'تم بدء معالجة الدفعة.']
        );
    }

    public function pause(ImportBatch $batch): JsonResponse
    {
        $batch = $this->imports->pause($batch);

        return response()->json(
            $this->imports->payload($batch) + ['message' => 'تم إيقاف الدفعة مؤقتًا.']
        );
    }

    public function resume(ImportBatch $batch): JsonResponse
    {
        $batch = $this->imports->resume($batch);

        return response()->json(
            $this->imports->payload($batch) + ['message' => 'تم استكمال معالجة الدفعة.']
        );
    }
}
