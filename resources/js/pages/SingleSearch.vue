<script setup>
import { reactive, ref } from 'vue';
import { api } from '../api';

const form = reactive({
    barcode: '',
    name_en: '',
    name_ar: '',
    brand: '',
    size: '',
    shade: '',
});

const loading = ref(false);
const errorMessage = ref('');
const fieldErrors = ref({});
const result = ref(null);

const processingImages = ref(false);
const imageError = ref('');
const imageResult = ref(null);

const aiReferenceUrl = ref('');
const verifyingImages = ref(false);
const visionError = ref('');
const visionResult = ref(null);
const generatingText = ref(false);
const textError = ref('');
const textResult = ref(null);

function visionImage(imageId) {
    return (visionResult.value?.images || []).find((image) => image.id === imageId) || null;
}

function formatConfidence(value) {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    return Number(value).toFixed(3);
}

async function verifyImages() {
    if (!result.value?.product?.id) {
        return;
    }

    verifyingImages.value = true;
    visionError.value = '';
    visionResult.value = null;

    const body = {};
    if (aiReferenceUrl.value.trim() !== '') {
        body.reference_image_url = aiReferenceUrl.value.trim();
    }

    try {
        visionResult.value = await api(`/api/products/${result.value.product.id}/verify-images`, {
            method: 'POST',
            body,
        });

        if (visionResult.value?.product) {
            Object.assign(result.value.product, visionResult.value.product);
            if (visionResult.value.product.reference_image_url) {
                aiReferenceUrl.value = visionResult.value.product.reference_image_url;
            }
        }

        if (visionResult.value?.images && imageResult.value) {
            imageResult.value.images = visionResult.value.images;
        }
    } catch (error) {
        visionError.value = error.message;
    } finally {
        verifyingImages.value = false;
    }
}

async function generateText() {
    if (!result.value?.product?.id) {
        return;
    }

    generatingText.value = true;
    textError.value = '';
    textResult.value = null;

    try {
        textResult.value = await api(`/api/products/${result.value.product.id}/generate-text`, {
            method: 'POST',
        });

        if (textResult.value?.product) {
            Object.assign(result.value.product, textResult.value.product);
        }
    } catch (error) {
        textError.value = error.message;
    } finally {
        generatingText.value = false;
    }
}

const imageStatusLabels = {
    candidate: 'مرشحة',
    rejected: 'مرفوضة',
    verified: 'متحقق منها',
    processed: 'جاهزة',
    failed: 'فشلت',
};

const imageStatusClasses = {
    candidate: 'bg-slate-100 text-slate-600',
    rejected: 'bg-rose-50 text-rose-700',
    verified: 'bg-emerald-50 text-emerald-700',
    processed: 'bg-emerald-50 text-emerald-700',
    failed: 'bg-rose-50 text-rose-700',
};

function imageStatusLabel(status) {
    return imageStatusLabels[status] || status || '';
}

function imageStatusClass(status) {
    return imageStatusClasses[status] || 'bg-slate-100 text-slate-600';
}

async function processImages() {
    if (!result.value?.product?.id) {
        return;
    }

    processingImages.value = true;
    imageError.value = '';
    imageResult.value = null;

    try {
        imageResult.value = await api(`/api/products/${result.value.product.id}/images/process`, {
            method: 'POST',
        });

        if (imageResult.value?.product && result.value?.product) {
            Object.assign(result.value.product, imageResult.value.product);
        }
    } catch (error) {
        imageError.value = error.message;
        imageProcessFieldErrors(error);
    } finally {
        processingImages.value = false;
    }
}

function imageProcessFieldErrors(error) {
    if (error?.errors && Object.keys(error.errors).length) {
        const first = Object.values(error.errors)[0];
        if (Array.isArray(first) && first.length) {
            imageError.value = first[0];
        }
    }
}

const statusLabels = {
    pending: 'في الانتظار',
    processing: 'جاري المعالجة',
    needs_review: 'يحتاج مراجعة',
    not_found: 'مفيش نتائج',
    failed: 'فشل',
    approved: 'معتمد',
};

const statusClasses = {
    pending: 'bg-slate-100 text-slate-600',
    processing: 'bg-sky-50 text-sky-700',
    needs_review: 'bg-amber-50 text-amber-700',
    not_found: 'bg-slate-100 text-slate-600',
    failed: 'bg-rose-50 text-rose-700',
    approved: 'bg-emerald-50 text-emerald-700',
};

const attemptLabels = {
    found: 'تم العثور على تطابق',
    not_found: 'غير موجود',
    mismatch: 'باركود مختلف',
    error: 'خطأ في الـ API',
};

const attemptClasses = {
    found: 'bg-emerald-50 text-emerald-700',
    not_found: 'bg-slate-100 text-slate-600',
    mismatch: 'bg-amber-50 text-amber-700',
    error: 'bg-rose-50 text-rose-700',
};

function statusLabel(status) {
    return statusLabels[status] || status || 'غير معروف';
}

function statusClass(status) {
    return statusClasses[status] || 'bg-slate-100 text-slate-600';
}

function attemptLabel(status) {
    return attemptLabels[status] || status || '';
}

function attemptClass(status) {
    return attemptClasses[status] || 'bg-slate-100 text-slate-600';
}

function formatCost(value) {
    const number = Number(value || 0);
    return '$' + number.toFixed(4);
}

async function search() {
    loading.value = true;
    errorMessage.value = '';
    fieldErrors.value = {};
    result.value = null;
    imageResult.value = null;
    imageError.value = '';
    visionResult.value = null;
    visionError.value = '';
    textResult.value = null;
    textError.value = '';

    const body = {};
    for (const key of Object.keys(form)) {
        const value = form[key].trim();
        if (value !== '') {
            body[key] = value;
        }
    }

    try {
        result.value = await api('/api/search', { method: 'POST', body });
        aiReferenceUrl.value = result.value?.product?.reference_image_url || '';
    } catch (error) {
        errorMessage.value = error.message;
        fieldErrors.value = error.errors || {};
    } finally {
        loading.value = false;
    }
}

function clearForm() {
    for (const key of Object.keys(form)) {
        form[key] = '';
    }
    result.value = null;
    imageResult.value = null;
    imageError.value = '';
    errorMessage.value = '';
    fieldErrors.value = {};
    aiReferenceUrl.value = '';
    visionResult.value = null;
    visionError.value = '';
    textResult.value = null;
    textError.value = '';
}
</script>

<template>
    <div class="space-y-6">
        <header>
            <h1 class="text-2xl font-bold text-slate-900">بحث منتج واحد</h1>
            <p class="mt-1 text-sm text-slate-500">
                ابحث بباركود دولي (EAN-8 / EAN-13 / UPC-A / GTIN-14) أو باسم المنتج عربي / إنجليزي.
                الباركود اختياري، ومفيش اختراع لأي بيانات.
            </p>
        </header>

        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <form class="space-y-5" @submit.prevent="search">
                <div class="grid gap-5 md:grid-cols-2">
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="barcode">الباركود الدولي (اختياري)</label>
                        <input
                            id="barcode"
                            v-model="form.barcode"
                            type="text"
                            dir="ltr"
                            inputmode="numeric"
                            placeholder="مثال: 3560070791460"
                            class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                        />
                        <p class="mt-1 text-xs text-slate-500">لو موجود، بيتحقق من رقم التحقق ويبحث بالباركود الأول في Open Beauty / Food / Products Facts.</p>
                        <p v-if="fieldErrors.barcode" class="mt-1 text-xs font-medium text-rose-600">{{ fieldErrors.barcode[0] }}</p>
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="brand">الماركة (Brand)</label>
                        <input
                            id="brand"
                            v-model="form.brand"
                            type="text"
                            placeholder="مثال: Bionnex"
                            class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                        />
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="name_en">اسم المنتج بالإنجليزي</label>
                        <input
                            id="name_en"
                            v-model="form.name_en"
                            type="text"
                            dir="ltr"
                            placeholder="Bionnex Perfederm Cracked Heel Cream 50 ml"
                            class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                        />
                        <p v-if="fieldErrors.name_en" class="mt-1 text-xs font-medium text-rose-600">{{ fieldErrors.name_en[0] }}</p>
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="name_ar">اسم المنتج بالعربي</label>
                        <input
                            id="name_ar"
                            v-model="form.name_ar"
                            type="text"
                            placeholder="بايو نيكس كريم بيرفيديرم لتشققات الكعبين 50 مل"
                            class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                        />
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="size">الحجم (Size)</label>
                        <input
                            id="size"
                            v-model="form.size"
                            type="text"
                            placeholder="مثال: 50 ml"
                            class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                        />
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="shade">الدرجة / اللون (Shade)</label>
                        <input
                            id="shade"
                            v-model="form.shade"
                            type="text"
                            placeholder="مثال: 04 Caramel"
                            class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                        />
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <button
                        type="submit"
                        class="rounded-xl bg-teal-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-700 disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="loading"
                    >
                        {{ loading ? 'جاري البحث...' : 'ابحث عن المنتج' }}
                    </button>
                    <button
                        type="button"
                        class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-600 transition hover:bg-slate-50"
                        :disabled="loading"
                        @click="clearForm"
                    >
                        تفريغ الحقول
                    </button>
                    <span class="text-xs text-slate-500">الأكواد الملحقة بالأسماء (مثل 223 أو % 15) بتتشال تلقائيًا من استعلام البحث.</span>
                </div>
            </form>

            <div v-if="errorMessage" class="mt-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                {{ errorMessage }}
                <ul v-if="Object.keys(fieldErrors).length" class="mt-2 list-disc space-y-1 pr-5 text-xs">
                    <li v-for="(messages, field) in fieldErrors" :key="field">{{ messages[0] }}</li>
                </ul>
            </div>
        </section>

        <template v-if="result">
            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h2 class="font-semibold text-slate-900">نتيجة البحث</h2>
                        <p class="mt-1 text-sm text-slate-500">{{ result.product.match_reason || '—' }}</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span :class="['rounded-full px-3 py-1 text-xs font-semibold', statusClass(result.product.status)]">
                            {{ statusLabel(result.product.status) }}
                        </span>
                        <router-link
                            v-if="result.product.id"
                            :to="{ path: '/review', query: { product: result.product.id } }"
                            class="rounded-lg border border-teal-300 bg-teal-50 px-3 py-1 text-xs font-semibold text-teal-700 transition hover:bg-teal-100"
                        >
                            فتح في شاشة المراجعة
                        </router-link>
                    </div>
                </div>

                <div class="mt-5 grid gap-3 sm:grid-cols-3">
                    <div class="rounded-xl bg-slate-50 px-4 py-3">
                        <div class="text-xs text-slate-500">استدعاءات API</div>
                        <div class="mt-1 text-lg font-bold text-slate-800">{{ result.api_calls }}</div>
                    </div>
                    <div class="rounded-xl bg-slate-50 px-4 py-3">
                        <div class="text-xs text-slate-500">من الكاش (بدون تكلفة)</div>
                        <div class="mt-1 text-lg font-bold text-slate-800">{{ result.cache_hits }}</div>
                    </div>
                    <div class="rounded-xl bg-slate-50 px-4 py-3">
                        <div class="text-xs text-slate-500">التكلفة التقديرية</div>
                        <div class="mt-1 text-lg font-bold text-slate-800" dir="ltr">{{ formatCost(result.estimated_cost_usd) }}</div>
                    </div>
                </div>

                <div v-if="result.product.is_api_error || result.api_errors.length" class="mt-5 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                    <div class="font-semibold">حصل خطأ في الـ API — النتيجة ناقصة ومش معناها إن المنتج مش موجود.</div>
                    <div v-if="result.product.error_message" class="mt-2 break-words text-xs">{{ result.product.error_message }}</div>
                    <ul v-if="result.api_errors.length" class="mt-2 list-disc space-y-1 pr-5 text-xs">
                        <li v-for="(err, index) in result.api_errors" :key="index">
                            <span class="font-semibold">{{ err.provider_name || err.provider }}</span>
                            — {{ err.operation }}: {{ err.message }}
                        </li>
                    </ul>
                </div>
                <div v-else-if="result.product.status === 'not_found'" class="mt-5 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
                    مفيش نتائج مطابقة من الـ APIs (من غير أخطاء). جرّب تعديل الاسم أو إضافة الماركة/الحجم.
                </div>

                <div class="mt-5 grid gap-4 text-sm md:grid-cols-2">
                    <div v-if="result.product.name_en">
                        <span class="text-xs text-slate-500">الاسم الإنجليزي:</span>
                        <span class="font-medium text-slate-800" dir="ltr">{{ result.product.name_en }}</span>
                    </div>
                    <div v-if="result.product.name_ar">
                        <span class="text-xs text-slate-500">الاسم العربي:</span>
                        <span class="font-medium text-slate-800">{{ result.product.name_ar }}</span>
                    </div>
                    <div v-if="result.product.brand">
                        <span class="text-xs text-slate-500">الماركة:</span>
                        <span class="font-medium text-slate-800">{{ result.product.brand }}</span>
                    </div>
                    <div v-if="result.product.size">
                        <span class="text-xs text-slate-500">الحجم:</span>
                        <span class="font-medium text-slate-800" dir="ltr">{{ result.product.size }}</span>
                    </div>
                    <div v-if="result.product.barcode">
                        <span class="text-xs text-slate-500">الباركود:</span>
                        <span class="font-medium text-slate-800" dir="ltr">{{ result.product.barcode }}</span>
                    </div>
                    <div v-if="result.product.confidence !== null">
                        <span class="text-xs text-slate-500">الثقة:</span>
                        <span class="font-medium text-slate-800">{{ result.product.confidence }}</span>
                    </div>
                </div>

                <div class="mt-5 border-t border-slate-100 pt-5">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="font-semibold text-slate-900">معالجة الصور</h3>
                            <p class="mt-1 text-xs text-slate-500">
                                تحميل آمن للصور المرشحة (حتى 10)، رفض التالف والأقل من 800px، منع التكرار بـ phash،
                                إزالة الخلفية بـ rembg، ثم خلفية بيضاء مربعة 1200×1200 JPG بجودة 92.
                            </p>
                        </div>
                        <button
                            type="button"
                            class="rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-60"
                            :disabled="processingImages || !result.product.id"
                            @click="processImages"
                        >
                            {{ processingImages ? 'جاري معالجة الصور...' : 'معالجة الصور الآن' }}
                        </button>
                    </div>

                    <div v-if="imageError" class="mt-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                        {{ imageError }}
                    </div>

                    <div v-if="imageResult" class="mt-5 space-y-5">
                        <div class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                            <div class="rounded-xl bg-slate-50 px-3 py-2">
                                <div class="text-[11px] text-slate-500">مرشحات</div>
                                <div class="text-lg font-bold text-slate-800">{{ imageResult.summary.candidates }}</div>
                            </div>
                            <div class="rounded-xl bg-slate-50 px-3 py-2">
                                <div class="text-[11px] text-slate-500">تمت معالجتها</div>
                                <div class="text-lg font-bold text-slate-800">{{ imageResult.summary.processed }}</div>
                            </div>
                            <div class="rounded-xl bg-emerald-50 px-3 py-2">
                                <div class="text-[11px] text-emerald-700">محتفظ بها</div>
                                <div class="text-lg font-bold text-emerald-800">{{ imageResult.summary.kept }}</div>
                            </div>
                            <div class="rounded-xl bg-amber-50 px-3 py-2">
                                <div class="text-[11px] text-amber-700">محتاجة مراجعة</div>
                                <div class="text-lg font-bold text-amber-800">{{ imageResult.summary.flagged }}</div>
                            </div>
                            <div class="rounded-xl bg-slate-50 px-3 py-2">
                                <div class="text-[11px] text-slate-500">مرفوضة</div>
                                <div class="text-lg font-bold text-slate-800">{{ imageResult.summary.rejected }}</div>
                            </div>
                            <div class="rounded-xl bg-rose-50 px-3 py-2">
                                <div class="text-[11px] text-rose-700">فشلت</div>
                                <div class="text-lg font-bold text-rose-800">{{ imageResult.summary.failed }}</div>
                            </div>
                        </div>

                        <div v-if="imageResult.product.needs_review_reason" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                            {{ imageResult.product.needs_review_reason }}
                        </div>

                        <div v-if="imageResult.summary.models_used.length" class="text-xs text-slate-500">
                            موديلات rembg المستخدمة:
                            <span v-for="model in imageResult.summary.models_used" :key="model" class="mr-1 rounded bg-slate-100 px-2 py-0.5 text-slate-700" dir="ltr">{{ model }}</span>
                        </div>

                        <div>
                            <h4 class="text-sm font-semibold text-slate-800">الصور الجاهزة (خلفية بيضاء)</h4>
                            <p v-if="!imageResult.images.filter((img) => img.status === 'processed').length" class="mt-2 text-xs text-slate-500">مفيش صور جاهزة.</p>
                            <div class="mt-3 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <div
                                    v-for="image in imageResult.images.filter((img) => img.status === 'processed')"
                                    :key="image.id"
                                    :class="[
                                        'overflow-hidden rounded-xl border bg-white',
                                        image.needs_review ? 'border-amber-300 ring-2 ring-amber-100' : 'border-slate-200',
                                    ]"
                                >
                                    <a :href="image.processed_url" target="_blank" rel="noopener noreferrer" class="flex aspect-square items-center justify-center bg-white">
                                        <img :src="image.processed_url" :alt="image.title || 'processed image'" class="h-full w-full object-contain" loading="lazy" />
                                    </a>
                                    <div class="space-y-1 border-t border-slate-100 p-3 text-xs">
                                        <div class="flex flex-wrap gap-1">
                                            <span v-if="image.is_main" class="rounded bg-teal-600 px-2 py-0.5 text-[10px] font-semibold text-white">الصورة الرئيسية</span>
                                            <span v-if="image.needs_review" class="rounded bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-800">تحتاج مراجعة</span>
                                            <span class="rounded bg-emerald-50 px-2 py-0.5 text-[10px] text-emerald-700">جاهزة</span>
                                        </div>
                                        <div v-if="image.review_note" class="text-amber-700" dir="ltr">{{ image.review_note }}</div>
                                        <div class="text-slate-500" dir="ltr">{{ image.width }} × {{ image.height }}px</div>
                                        <div v-if="image.match_confidence !== null && image.match_confidence !== undefined" class="text-slate-500" dir="ltr">
                                            Vision: {{ formatConfidence(image.match_confidence) }} — {{ image.match_reason }}
                                        </div>
                                        <div class="line-clamp-2 text-slate-600" dir="auto">{{ image.title || 'بدون عنوان' }}</div>
                                        <div class="flex gap-2 pt-1">
                                            <a :href="image.processed_url" target="_blank" rel="noopener noreferrer" class="text-teal-700 underline">فتح الصورة</a>
                                            <a v-if="image.original_url" :href="image.original_url" target="_blank" rel="noopener noreferrer" class="text-slate-500 underline">الأصل</a>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div v-if="imageResult.images.filter((img) => img.status !== 'processed').length">
                            <h4 class="text-sm font-semibold text-slate-800">باقي الصور المرشحة</h4>
                            <ul class="mt-2 space-y-2">
                                <li
                                    v-for="image in imageResult.images.filter((img) => img.status !== 'processed')"
                                    :key="image.id"
                                    class="flex flex-wrap items-start justify-between gap-2 rounded-xl border border-slate-100 px-3 py-2 text-xs"
                                >
                                    <div class="min-w-0 flex-1">
                                        <div class="line-clamp-1 font-medium text-slate-700" dir="auto">{{ image.title || image.source_url || 'صورة' }}</div>
                                        <div class="mt-1 break-words text-slate-500" dir="ltr">{{ image.rejection_reason || '—' }}</div>
                                    </div>
                                    <span :class="['rounded-full px-2.5 py-0.5 text-[10px] font-semibold', imageStatusClass(image.status)]">
                                        {{ imageStatusLabel(image.status) }}
                                    </span>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold text-slate-900">الذكاء الاصطناعي (Vision + توليد النصوص)</h2>
                <p class="mt-1 text-xs text-slate-500">
                    التحقق من الصور بموديل Gemini مقابل الصورة المرجعية (نفس الماركة/الخط/اللون/الحجم) — أقل من حد الثقة = يحتاج مراجعة.
                    وتوليد الاسم التجاري والوصف عربي/إنجليزي من بيانات المنتج والمصادر المحفوظة فقط بدون اختراع.
                </p>

                <div class="mt-4">
                    <label class="text-sm font-semibold text-slate-700" for="ai_reference_url">رابط الصورة المرجعية (اختياري — MainImageLink)</label>
                    <input
                        id="ai_reference_url"
                        v-model="aiReferenceUrl"
                        type="url"
                        dir="ltr"
                        placeholder="https://example.com/reference.jpg"
                        class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                    />
                    <p class="mt-1 text-xs text-slate-500">لازم يكون رابط http/https عام؛ العناوين الداخلية/الخاصة ممنوعة. لو موجود، بيتم تحميله بأمان ومقارنة صور المنتج الجاهزة بيه.</p>
                </div>

                <div class="mt-4 flex flex-wrap gap-3">
                    <button
                        type="button"
                        class="rounded-xl bg-violet-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-violet-700 disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="verifyingImages || !result.product.id"
                        @click="verifyImages"
                    >
                        {{ verifyingImages ? 'جاري التحقق من الصور...' : 'التحقق من الصور (Vision)' }}
                    </button>
                    <button
                        type="button"
                        class="rounded-xl bg-slate-800 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-slate-900 disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="generatingText || !result.product.id"
                        @click="generateText"
                    >
                        {{ generatingText ? 'جاري توليد النصوص...' : 'توليد النصوص (عربي/إنجليزي)' }}
                    </button>
                </div>

                <div v-if="visionError" class="mt-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                    {{ visionError }}
                </div>

                <div v-if="visionResult" class="mt-5 space-y-4">
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                        <div class="rounded-xl bg-slate-50 px-3 py-2">
                            <div class="text-[11px] text-slate-500">تم فحصها</div>
                            <div class="text-lg font-bold text-slate-800">{{ visionResult.summary.checked }}</div>
                        </div>
                        <div class="rounded-xl bg-emerald-50 px-3 py-2">
                            <div class="text-[11px] text-emerald-700">مطابقة</div>
                            <div class="text-lg font-bold text-emerald-800">{{ visionResult.summary.matched }}</div>
                        </div>
                        <div class="rounded-xl bg-amber-50 px-3 py-2">
                            <div class="text-[11px] text-amber-700">محتاجة مراجعة</div>
                            <div class="text-lg font-bold text-amber-800">{{ visionResult.summary.flagged }}</div>
                        </div>
                        <div class="rounded-xl bg-slate-50 px-3 py-2">
                            <div class="text-[11px] text-slate-500">الثقة / الحد</div>
                            <div class="text-sm font-bold text-slate-800" dir="ltr">
                                {{ formatConfidence(visionResult.summary.confidence) }} / {{ visionResult.summary.threshold }}
                            </div>
                        </div>
                        <div class="rounded-xl bg-slate-50 px-3 py-2">
                            <div class="text-[11px] text-slate-500">الموديل</div>
                            <div class="truncate text-xs font-semibold text-slate-700" dir="ltr">{{ visionResult.summary.model }}</div>
                            <div class="mt-0.5 text-[10px] text-slate-500">
                                {{ visionResult.summary.cached ? 'من الكاش (بدون تكلفة)' : 'تكلفة تقديرية ' + formatCost(visionResult.summary.cost_usd) }}
                            </div>
                        </div>
                    </div>

                    <div v-if="!visionResult.summary.reference_used" class="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-600">
                        {{ aiReferenceUrl.trim() ? 'تعذر استخدام الصورة المرجعية (تحميل فشل أو غير آمنة)، فتمت المقارنة ببيانات المنتج فقط.' : 'مفيش صورة مرجعية — تمت المقارنة ببيانات المنتج فقط.' }}
                    </div>

                    <div v-if="visionResult.product.needs_review_reason" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        {{ visionResult.product.needs_review_reason }}
                    </div>

                    <ul class="space-y-3">
                        <li
                            v-for="item in visionResult.summary.results"
                            :key="item.image_id"
                            :class="[
                                'flex gap-3 rounded-xl border p-3',
                                item.flagged ? 'border-amber-300 bg-amber-50/40' : 'border-emerald-200 bg-emerald-50/30',
                            ]"
                        >
                            <div class="h-20 w-20 shrink-0 overflow-hidden rounded-lg border border-slate-200 bg-white">
                                <img
                                    v-if="visionImage(item.image_id)?.processed_url"
                                    :src="visionImage(item.image_id).processed_url"
                                    :alt="'image ' + item.index"
                                    class="h-full w-full object-contain"
                                    loading="lazy"
                                />
                            </div>
                            <div class="min-w-0 flex-1 text-xs">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-semibold text-slate-800">صورة #{{ item.index }}</span>
                                    <span :class="['rounded-full px-2 py-0.5 text-[10px] font-semibold', item.is_match ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800']">
                                        {{ item.is_match ? 'مطابقة' : 'غير مطابقة' }}
                                    </span>
                                    <span v-if="item.flagged" class="rounded-full bg-amber-100 px-2 py-0.5 text-[10px] font-semibold text-amber-800">تحتاج مراجعة</span>
                                    <span class="text-slate-500" dir="ltr">confidence {{ formatConfidence(item.confidence) }}</span>
                                </div>
                                <p class="mt-1 leading-relaxed text-slate-600" dir="auto">{{ item.reason }}</p>
                            </div>
                        </li>
                    </ul>

                    <div v-if="!imageResult" class="text-xs text-slate-500">
                        الصور الجاهزة اتعرضت في قسم المعالجة فوق لو كانت معالجة قبل كده.
                    </div>
                </div>

                <div v-if="textError" class="mt-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                    {{ textError }}
                </div>

                <div v-if="textResult" class="mt-5 space-y-4">
                    <div class="flex flex-wrap items-center gap-2 text-xs">
                        <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-700" dir="ltr">{{ textResult.summary.model }}</span>
                        <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-700">
                            {{ textResult.summary.cached ? 'من الكاش (بدون تكلفة)' : 'تكلفة تقديرية ' + formatCost(textResult.summary.cost_usd) }}
                        </span>
                        <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-700">
                            المصادر المستخدمة: {{ textResult.summary.sources_used }} / {{ textResult.summary.sources_provided }}
                        </span>
                        <span v-if="!textResult.summary.complete" class="rounded-full bg-amber-100 px-2.5 py-1 text-amber-800">
                            حقول ناقصة: {{ textResult.summary.missing_fields.join(', ') }}
                        </span>
                    </div>

                    <div class="grid gap-4 md:grid-cols-2">
                        <div class="rounded-xl border border-slate-200 p-4">
                            <div class="text-xs font-semibold text-slate-500">الاسم التجاري (إنجليزي)</div>
                            <div class="mt-1 text-sm font-semibold text-slate-800" dir="ltr">{{ textResult.text.name_en || '—' }}</div>
                            <div class="mt-3 text-xs font-semibold text-slate-500">Short description (EN)</div>
                            <p class="mt-1 text-sm leading-relaxed text-slate-700" dir="ltr">{{ textResult.text.short_description_en || '—' }}</p>
                            <div class="mt-3 text-xs font-semibold text-slate-500">Description (EN)</div>
                            <p class="mt-1 whitespace-pre-line text-sm leading-relaxed text-slate-700" dir="ltr">{{ textResult.text.description_en || '—' }}</p>
                        </div>
                        <div class="rounded-xl border border-slate-200 p-4">
                            <div class="text-xs font-semibold text-slate-500">الاسم التجاري (عربي)</div>
                            <div class="mt-1 text-sm font-semibold text-slate-800" dir="auto">{{ textResult.text.name_ar || '—' }}</div>
                            <div class="mt-3 text-xs font-semibold text-slate-500">وصف قصير (AR)</div>
                            <p class="mt-1 text-sm leading-relaxed text-slate-700" dir="auto">{{ textResult.text.short_description_ar || '—' }}</p>
                            <div class="mt-3 text-xs font-semibold text-slate-500">الوصف (AR)</div>
                            <p class="mt-1 whitespace-pre-line text-sm leading-relaxed text-slate-700" dir="auto">{{ textResult.text.description_ar || '—' }}</p>
                        </div>
                    </div>

                    <div v-if="textResult.sources.length">
                        <h4 class="text-sm font-semibold text-slate-800">روابط المصادر المستخدمة</h4>
                        <ul class="mt-2 space-y-1 text-xs">
                            <li v-for="source in textResult.sources" :key="source.id" class="break-words">
                                <a :href="source.url" target="_blank" rel="noopener noreferrer" class="text-teal-700 underline" dir="ltr">{{ source.title || source.url }}</a>
                                <span class="text-slate-400" dir="ltr"> ({{ source.provider || source.source_type }})</span>
                            </li>
                        </ul>
                    </div>
                </div>
            </section>

            <section v-if="result.barcode_match || result.barcode_attempts.length" class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold text-slate-900">نتيجة البحث بالباركود</h2>

                <div v-if="result.barcode_match" class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                    تم العثور على تطابق مطابق تمامًا للباركود في
                    <span class="font-semibold">{{ result.barcode_match.provider_name }}</span>
                    <span dir="ltr">({{ result.barcode_match.code }})</span>.
                    <a :href="result.barcode_match.source_url" target="_blank" rel="noopener noreferrer" class="underline">فتح المصدر</a>
                    <div v-if="result.barcode_match.cached" class="mt-1 text-xs">النتيجة من الكاش.</div>
                    <dl v-if="result.barcode_match.fields" class="mt-3 grid gap-2 text-xs sm:grid-cols-2">
                        <div v-for="(value, key) in result.barcode_match.fields" :key="key" class="flex gap-2">
                            <dt class="font-semibold text-emerald-900">{{ key }}:</dt>
                            <dd class="break-words text-emerald-800" dir="auto">{{ value }}</dd>
                        </div>
                    </dl>
                </div>

                <div v-if="result.barcode_attempts.length" class="mt-4 overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead>
                            <tr class="border-b border-slate-200 text-right text-xs text-slate-500">
                                <th class="px-3 py-2">المصدر</th>
                                <th class="px-3 py-2">الحالة</th>
                                <th class="px-3 py-2">HTTP</th>
                                <th class="px-3 py-2">كاش</th>
                                <th class="px-3 py-2">ملاحظات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(attempt, index) in result.barcode_attempts" :key="index" class="border-b border-slate-100">
                                <td class="px-3 py-2 font-medium text-slate-700">{{ attempt.provider_name || attempt.provider }}</td>
                                <td class="px-3 py-2">
                                    <span :class="['rounded-full px-2.5 py-0.5 text-[11px] font-semibold', attemptClass(attempt.status)]">
                                        {{ attemptLabel(attempt.status) }}
                                    </span>
                                </td>
                                <td class="px-3 py-2 text-slate-600" dir="ltr">{{ attempt.http_status ?? '—' }}</td>
                                <td class="px-3 py-2 text-slate-600">{{ attempt.cached ? 'نعم' : 'لا' }}</td>
                                <td class="px-3 py-2 text-xs text-slate-500">
                                    <span v-if="attempt.matched_code" dir="ltr">باركود مختلف: {{ attempt.matched_code }}</span>
                                    <span v-else>{{ attempt.message || '—' }}</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section v-if="result.web_queries.length || result.image_queries.length" class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold text-slate-900">استعلامات البحث (Serper)</h2>
                <div class="mt-4 space-y-3 text-sm">
                    <div v-if="result.web_queries.length">
                        <div class="text-xs font-semibold text-slate-500">بحث الويب:</div>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <span v-for="q in result.web_queries" :key="q.query" class="rounded-lg bg-slate-100 px-2.5 py-1 text-xs text-slate-700">
                                <span dir="auto">{{ q.query }}</span>
                                <span class="text-slate-400" dir="ltr">({{ q.hl }})</span>
                            </span>
                        </div>
                    </div>
                    <div v-if="result.image_queries.length">
                        <div class="text-xs font-semibold text-slate-500">بحث الصور:</div>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <span v-for="q in result.image_queries" :key="q.query" class="rounded-lg bg-slate-100 px-2.5 py-1 text-xs text-slate-700">
                                <span dir="auto">{{ q.query }}</span>
                                <span class="text-slate-400" dir="ltr">({{ q.hl }})</span>
                            </span>
                        </div>
                    </div>
                </div>
            </section>

            <section v-if="result.knowledge_graph" class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold text-slate-900">Knowledge Graph</h2>
                <div class="mt-3 text-sm">
                    <div class="font-semibold text-slate-800">{{ result.knowledge_graph.title }}</div>
                    <p class="mt-1 text-slate-600">{{ result.knowledge_graph.description }}</p>
                    <a
                        v-if="result.knowledge_graph.website || result.knowledge_graph.description_link"
                        :href="result.knowledge_graph.description_link || result.knowledge_graph.website"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="mt-2 inline-block text-xs text-teal-700 underline"
                        dir="ltr"
                    >
                        {{ result.knowledge_graph.website || result.knowledge_graph.description_link }}
                    </a>
                </div>
            </section>

            <section v-if="result.web_results.length" class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold text-slate-900">نتائج الويب ({{ result.web_results.length }})</h2>
                <ol class="mt-4 space-y-3">
                    <li v-for="item in result.web_results" :key="item.link" class="rounded-xl border border-slate-100 p-3">
                        <a :href="item.link" target="_blank" rel="noopener noreferrer" class="text-sm font-semibold text-teal-700 hover:underline" dir="auto">
                            {{ item.title || item.link }}
                        </a>
                        <div class="mt-1 text-xs text-slate-400" dir="ltr">{{ item.domain }}</div>
                        <p v-if="item.snippet" class="mt-1 text-xs leading-relaxed text-slate-600" dir="auto">{{ item.snippet }}</p>
                        <div class="mt-1 text-[11px] text-slate-400">استعلام: {{ item.query }}</div>
                    </li>
                </ol>
            </section>

            <section v-if="result.image_candidates.length && !imageResult" class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold text-slate-900">صور مرشحة ({{ result.image_candidates.length }})</h2>
                <p class="mt-1 text-xs text-slate-500">دي مجرد صور مرشحة من البحث — التحميل والفلترة وإزالة الخلفية هيتموا في مرحلة الصور.</p>
                <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div v-for="image in result.image_candidates" :key="image.id" class="overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
                        <a :href="image.image_url" target="_blank" rel="noopener noreferrer" class="flex h-44 items-center justify-center bg-white">
                            <img :src="image.image_url" :alt="image.title || 'candidate image'" class="h-full w-full object-contain" loading="lazy" />
                        </a>
                        <div class="space-y-1 p-3 text-xs">
                            <div class="line-clamp-2 font-medium text-slate-700" dir="auto">{{ image.title || 'بدون عنوان' }}</div>
                            <div class="text-slate-400" dir="ltr">{{ image.domain }}</div>
                            <div v-if="image.width && image.height" class="text-slate-500" dir="ltr">{{ image.width }} × {{ image.height }}</div>
                            <div class="flex flex-wrap gap-1">
                                <span class="rounded bg-slate-200 px-1.5 py-0.5 text-[10px] text-slate-600">{{ image.provider }}</span>
                                <span v-if="image.source" class="rounded bg-slate-200 px-1.5 py-0.5 text-[10px] text-slate-600">{{ image.source }}</span>
                                <span v-if="image.page_url" class="rounded bg-teal-50 px-1.5 py-0.5 text-[10px] text-teal-700">
                                    <a :href="image.page_url" target="_blank" rel="noopener noreferrer">صفحة المصدر</a>
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </template>
    </div>
</template>
