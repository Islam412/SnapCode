<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api } from '../api';

const route = useRoute();
const router = useRouter();

const statusTabs = [
    { value: 'needs_review', label: 'تحتاج مراجعة' },
    { value: 'approved', label: 'معتمد' },
    { value: 'not_found', label: 'مفيش نتائج' },
    { value: 'failed', label: 'فشل' },
    { value: 'all', label: 'الكل' },
];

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

const textFields = [
    'name_en',
    'name_ar',
    'description_en',
    'description_ar',
    'short_description_en',
    'short_description_ar',
];

const filters = reactive({
    status: 'needs_review',
    q: '',
    page: 1,
    per_page: 20,
});

const list = ref({ data: [], meta: {}, counts: {} });
const listLoading = ref(false);
const listError = ref('');

const selectedId = ref(null);
const detail = ref(null);
const detailLoading = ref(false);
const detailError = ref('');

const form = reactive({
    name_en: '',
    name_ar: '',
    description_en: '',
    description_ar: '',
    short_description_en: '',
    short_description_ar: '',
});
const referenceUrl = ref('');

const dirty = computed(() => {
    const product = detail.value?.product;
    if (!product) {
        return false;
    }

    return (
        textFields.some((key) => String(form[key] ?? '').trim() !== String(product[key] ?? '').trim()) ||
        referenceUrl.value.trim() !== String(product.reference_image_url || '').trim()
    );
});

const keptImages = computed(() =>
    (detail.value?.images || []).filter((image) => ['processed', 'verified'].includes(image.status)),
);
const inactiveImages = computed(() =>
    (detail.value?.images || []).filter((image) => !['processed', 'verified'].includes(image.status)),
);
const original = computed(() => detail.value?.product?.original || {});
const usedSourceUrls = computed(() => new Set(detail.value?.product?.text_sources || []));

const saving = ref(false);
const saveMessage = ref('');
const saveError = ref('');
const fieldErrors = ref({});

const approving = ref(false);
const approveError = ref('');
const approveMessage = ref('');
const approveWarnings = ref([]);

const imageBusy = ref(false);
const imageError = ref('');
const imageMessage = ref('');
const uploadInput = ref(null);

const aiBusy = ref(false);
const aiError = ref('');
const aiMessage = ref('');

function statusLabel(status) {
    return statusLabels[status] || status || 'غير معروف';
}

function statusClass(status) {
    return statusClasses[status] || 'bg-slate-100 text-slate-600';
}

function formatConfidence(value) {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return Number(value).toFixed(3);
}

function formatDate(value) {
    if (!value) {
        return '—';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }

    return date.toLocaleString('ar-EG', { dateStyle: 'medium', timeStyle: 'short' });
}

function originalValue(key) {
    const value = original.value?.[key];
    if (value === undefined || value === null || String(value).trim() === '') {
        return '—';
    }

    return String(value);
}

function clearMessages() {
    saveMessage.value = '';
    saveError.value = '';
    fieldErrors.value = {};
    approveError.value = '';
    approveMessage.value = '';
    approveWarnings.value = [];
    imageError.value = '';
    imageMessage.value = '';
    aiError.value = '';
    aiMessage.value = '';
}

function fillForm(product) {
    for (const key of textFields) {
        form[key] = product?.[key] ?? '';
    }
    referenceUrl.value = product?.reference_image_url || '';
}

function applyDetail(data) {
    if (!data?.product) {
        return;
    }

    detail.value = {
        product: data.product,
        images: data.images || [],
        sources: data.sources || [],
        review: data.review || {},
    };
    fillForm(data.product);
}

function syncQuery(id) {
    if (Number(route.query.product) === id) {
        return;
    }

    router.replace({ query: { ...route.query, product: id } }).catch(() => {});
}

async function loadList() {
    listLoading.value = true;
    listError.value = '';

    const params = new URLSearchParams();
    params.set('status', filters.status);
    if (filters.q.trim() !== '') {
        params.set('q', filters.q.trim());
    }
    params.set('page', String(filters.page));
    params.set('per_page', String(filters.per_page));

    try {
        list.value = await api('/api/products?' + params.toString());
        if (filters.page > (list.value.meta?.last_page || 1)) {
            filters.page = list.value.meta.last_page;
            await loadList();
        }
    } catch (error) {
        listError.value = error.message;
    } finally {
        listLoading.value = false;
    }
}

async function openProduct(id) {
    selectedId.value = id;
    detailLoading.value = true;
    detailError.value = '';
    detail.value = null;
    clearMessages();
    syncQuery(id);

    try {
        const data = await api(`/api/products/${id}`);
        applyDetail(data);
    } catch (error) {
        detailError.value = error.message;
        detail.value = null;
    } finally {
        detailLoading.value = false;
    }
}

async function refreshDetail() {
    if (!selectedId.value) {
        return;
    }

    const hadEdits = dirty.value;
    const edits = {};
    if (hadEdits) {
        for (const key of textFields) {
            edits[key] = form[key];
        }
        edits.reference_image_url = referenceUrl.value;
    }

    try {
        const data = await api(`/api/products/${selectedId.value}`);
        applyDetail(data);
        if (hadEdits) {
            for (const key of textFields) {
                form[key] = edits[key];
            }
            referenceUrl.value = edits.reference_image_url;
        }
    } catch (error) {
        detailError.value = error.message;
    }
}

async function browse({ clearWhenEmpty = true } = {}) {
    await loadList();
    const items = list.value.data;

    if (items.length) {
        if (!items.some((item) => item.id === selectedId.value)) {
            await openProduct(items[0].id);
        }
    } else if (clearWhenEmpty) {
        selectedId.value = null;
        detail.value = null;
    }
}

async function setStatus(status) {
    if (filters.status === status) {
        return;
    }

    filters.status = status;
    filters.page = 1;
    await browse();
}

async function goToPage(page) {
    const lastPage = list.value.meta?.last_page || 1;
    if (page < 1 || page > lastPage || listLoading.value) {
        return;
    }

    filters.page = page;
    await browse();
}

async function saveProduct() {
    if (!detail.value?.product || saving.value) {
        return false;
    }

    saving.value = true;
    saveMessage.value = '';
    saveError.value = '';
    fieldErrors.value = {};

    const body = { reference_image_url: referenceUrl.value.trim() || null };
    for (const key of textFields) {
        const value = String(form[key] ?? '').trim();
        body[key] = value === '' ? null : value;
    }

    try {
        const data = await api(`/api/products/${detail.value.product.id}`, { method: 'PUT', body });
        applyDetail(data);
        saveMessage.value = data.message || 'تم حفظ التعديلات.';
        await loadList();

        return true;
    } catch (error) {
        saveError.value = error.message;
        fieldErrors.value = error.errors || {};

        return false;
    } finally {
        saving.value = false;
    }
}

async function approveProduct() {
    if (!detail.value?.product || approving.value) {
        return;
    }

    approveError.value = '';
    approveMessage.value = '';
    approveWarnings.value = [];

    if (dirty.value) {
        const saved = await saveProduct();
        if (!saved) {
            approveError.value = 'فشل حفظ التعديلات قبل الاعتماد.';

            return;
        }
        saveMessage.value = '';
    }

    approving.value = true;

    try {
        const data = await api(`/api/products/${detail.value.product.id}/approve`, { method: 'POST' });
        applyDetail(data);
        approveWarnings.value = data.warnings || [];
        approveMessage.value = data.message || 'تم اعتماد المنتج.';
        await loadList();
    } catch (error) {
        approveError.value = error.message;
        fieldErrors.value = error.errors || {};
    } finally {
        approving.value = false;
    }
}

async function unapproveProduct() {
    if (!detail.value?.product || approving.value) {
        return;
    }

    approving.value = true;
    approveError.value = '';
    approveMessage.value = '';
    approveWarnings.value = [];

    try {
        const data = await api(`/api/products/${detail.value.product.id}/unapprove`, { method: 'POST' });
        applyDetail(data);
        approveMessage.value = data.message || 'تم إلغاء الاعتماد.';
        await loadList();
    } catch (error) {
        approveError.value = error.message;
    } finally {
        approving.value = false;
    }
}

async function runImageAction(request, successMessage) {
    if (!selectedId.value || imageBusy.value) {
        return;
    }

    imageBusy.value = true;
    imageError.value = '';
    imageMessage.value = '';

    try {
        await request();
        await refreshDetail();
        imageMessage.value = successMessage;
        await loadList();
    } catch (error) {
        imageError.value = error.message;
    } finally {
        imageBusy.value = false;
    }
}

function setMainImage(image) {
    if (!detail.value?.product || image.is_main) {
        return;
    }

    return runImageAction(
        () => api(`/api/products/${detail.value.product.id}/images/${image.id}/main`, { method: 'POST' }),
        'تم اختيار الصورة الرئيسية.',
    );
}

function moveImage(image, direction) {
    if (!detail.value?.product) {
        return;
    }

    const images = keptImages.value;
    const index = images.findIndex((item) => item.id === image.id);
    const target = index + direction;

    if (index < 0 || target < 0 || target >= images.length) {
        return;
    }

    const ids = images.map((item) => item.id);
    [ids[index], ids[target]] = [ids[target], ids[index]];

    return runImageAction(
        () =>
            api(`/api/products/${detail.value.product.id}/images/reorder`, {
                method: 'POST',
                body: { image_ids: ids },
            }),
        'تم تحديث ترتيب الصور (الأولى هي الرئيسية).',
    );
}

function deleteImage(image) {
    if (!detail.value?.product) {
        return;
    }

    const label = image.is_main ? 'الصورة الرئيسية' : 'الصورة';
    if (!window.confirm(`متأكد إنك عايز تحذف ${label}؟ الملفات هتتحذف نهائيًا.`)) {
        return;
    }

    return runImageAction(
        () => api(`/api/products/${detail.value.product.id}/images/${image.id}`, { method: 'DELETE' }),
        'تم حذف الصورة.',
    );
}

function chooseFile() {
    uploadInput.value?.click();
}

async function onUploadChange(event) {
    const file = event.target.files?.[0];
    if (!file || !selectedId.value || imageBusy.value) {
        return;
    }

    imageBusy.value = true;
    imageError.value = '';
    imageMessage.value = '';

    const body = new FormData();
    body.append('image', file);

    try {
        const data = await api(`/api/products/${selectedId.value}/images/upload`, { method: 'POST', body });
        await refreshDetail();
        imageMessage.value = data.message || 'تم رفع الصورة ومعالجتها.';
        await loadList();
    } catch (error) {
        const firstError = Object.values(error.errors || {})[0];
        imageError.value = Array.isArray(firstError) && firstError.length ? firstError[0] : error.message;
    } finally {
        imageBusy.value = false;
        if (uploadInput.value) {
            uploadInput.value.value = '';
        }
    }
}

async function verifyImages() {
    if (!selectedId.value || aiBusy.value) {
        return;
    }

    aiBusy.value = true;
    aiError.value = '';
    aiMessage.value = '';

    const body = {};
    if (referenceUrl.value.trim() !== '') {
        body.reference_image_url = referenceUrl.value.trim();
    }

    try {
        const data = await api(`/api/products/${selectedId.value}/verify-images`, { method: 'POST', body });
        await refreshDetail();
        const summary = data.summary || {};
        aiMessage.value =
            `تم التحقق من ${summary.checked ?? 0} صورة: ${summary.matched ?? 0} مطابقة و${summary.flagged ?? 0} تحتاج مراجعة.` +
            (summary.reference_used ? ' (تم استخدام الصورة المرجعية)' : ' (بدون صورة مرجعية)') +
            (summary.cached ? ' — من الكاش' : '');
        await loadList();
    } catch (error) {
        aiError.value = error.message;
    } finally {
        aiBusy.value = false;
    }
}

async function generateText() {
    if (!selectedId.value || aiBusy.value) {
        return;
    }

    aiBusy.value = true;
    aiError.value = '';
    aiMessage.value = '';

    try {
        const data = await api(`/api/products/${selectedId.value}/generate-text`, { method: 'POST' });
        await refreshDetail();
        const summary = data.summary || {};
        const missing = summary.missing_fields?.length ? ` — حقول ناقصة: ${summary.missing_fields.join('، ')}` : '';
        aiMessage.value =
            `تم توليد النصوص${summary.cached ? ' من الكاش' : ''}${missing}. راجعها وعدّلها قبل الاعتماد.`;
        await loadList();
    } catch (error) {
        aiError.value = error.message;
    } finally {
        aiBusy.value = false;
    }
}

onMounted(async () => {
    const queryId = Number(route.query.product);
    await loadList();

    if (Number.isFinite(queryId) && queryId > 0) {
        await openProduct(queryId);
    } else if (list.value.data.length) {
        await openProduct(list.value.data[0].id);
    }
});
</script>

<template>
    <div class="space-y-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold text-slate-900">المراجعة</h1>
                <p class="mt-1 text-sm text-slate-500">
                    قارن البيانات الأصلية بالجديدة، راجع الصور واختار الرئيسية ورتّبها أو احذفها، ارفع صورة يدوي، عدّل النصوص، ثم اعتمد المنتج للتصدير.
                </p>
            </div>
            <button
                type="button"
                class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-600 transition hover:bg-slate-50 disabled:opacity-60"
                :disabled="listLoading"
                @click="browse()"
            >
                {{ listLoading ? 'جاري التحديث...' : 'تحديث القائمة' }}
            </button>
        </header>

        <div class="grid gap-6 xl:grid-cols-[370px_minmax(0,1fr)]">
            <aside class="space-y-4">
                <section class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <form class="flex gap-2" @submit.prevent="browse()">
                        <input
                            v-model="filters.q"
                            type="text"
                            placeholder="ابحث بالاسم / SKU / باركود"
                            class="w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                        />
                        <button
                            type="submit"
                            class="shrink-0 rounded-xl bg-teal-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-teal-700"
                        >
                            بحث
                        </button>
                    </form>

                    <div class="mt-3 flex flex-wrap gap-1.5">
                        <button
                            v-for="tab in statusTabs"
                            :key="tab.value"
                            type="button"
                            class="rounded-full px-3 py-1.5 text-xs font-semibold transition"
                            :class="
                                filters.status === tab.value
                                    ? 'bg-slate-900 text-white'
                                    : 'bg-slate-100 text-slate-600 hover:bg-slate-200'
                            "
                            @click="setStatus(tab.value)"
                        >
                            {{ tab.label }}
                            <span class="opacity-70">({{ list.counts?.[tab.value] ?? 0 }})</span>
                        </button>
                    </div>

                    <div v-if="listError" class="mt-3 rounded-xl border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800">
                        {{ listError }}
                    </div>

                    <div class="mt-4 max-h-[65vh] space-y-2 overflow-y-auto pl-1">
                        <div v-if="listLoading && !list.data.length" class="py-8 text-center text-sm text-slate-500">
                            جاري تحميل المنتجات...
                        </div>
                        <div v-else-if="!list.data.length" class="rounded-xl border border-dashed border-slate-300 py-8 text-center text-sm text-slate-500">
                            مفيش منتجات في التصنيف ده.
                        </div>

                        <button
                            v-for="item in list.data"
                            :key="item.id"
                            type="button"
                            class="w-full rounded-xl border p-3 text-right transition"
                            :class="
                                selectedId === item.id
                                    ? 'border-teal-500 bg-teal-50/60 ring-2 ring-teal-100'
                                    : 'border-slate-200 bg-white hover:bg-slate-50'
                            "
                            @click="openProduct(item.id)"
                        >
                            <div class="flex items-start gap-3">
                                <img
                                    v-if="item.main_image_url"
                                    :src="item.main_image_url"
                                    alt=""
                                    loading="lazy"
                                    class="h-14 w-14 shrink-0 rounded-lg border border-slate-200 bg-white object-contain"
                                />
                                <div
                                    v-else
                                    class="flex h-14 w-14 shrink-0 items-center justify-center rounded-lg border border-dashed border-slate-300 text-[10px] text-slate-400"
                                >
                                    مفيش صورة
                                </div>

                                <div class="min-w-0 flex-1">
                                    <div class="flex items-start justify-between gap-2">
                                        <span class="line-clamp-1 text-sm font-semibold text-slate-800" dir="auto">
                                            {{ item.name_en || item.name_ar || `منتج #${item.id}` }}
                                        </span>
                                        <span
                                            :class="[
                                                'shrink-0 rounded-full px-2 py-0.5 text-[10px] font-semibold',
                                                statusClass(item.status),
                                            ]"
                                        >
                                            {{ statusLabel(item.status) }}
                                        </span>
                                    </div>
                                    <div class="mt-0.5 line-clamp-1 text-xs text-slate-500" dir="auto">
                                        {{ item.name_ar || '—' }}
                                    </div>
                                    <div class="mt-1 flex flex-wrap gap-x-2 gap-y-0.5 text-[11px] text-slate-500" dir="ltr">
                                        <span v-if="item.sku">SKU: {{ item.sku }}</span>
                                        <span v-if="item.barcode">{{ item.barcode }}</span>
                                        <span>#{{ item.id }}</span>
                                        <span v-if="item.duplicate_sku" class="font-semibold text-rose-600">SKU مكرر</span>
                                    </div>
                                    <div
                                        v-if="item.needs_review_reason"
                                        class="mt-1 line-clamp-2 text-[11px] text-amber-700"
                                        :title="item.needs_review_reason"
                                    >
                                        {{ item.needs_review_reason }}
                                    </div>
                                </div>
                            </div>
                        </button>
                    </div>

                    <div class="mt-3 flex items-center justify-between gap-2 border-t border-slate-100 pt-3 text-xs text-slate-500">
                        <button
                            type="button"
                            class="rounded-lg border border-slate-200 px-3 py-1.5 font-semibold text-slate-600 disabled:opacity-40"
                            :disabled="(list.meta?.current_page || 1) <= 1 || listLoading"
                            @click="goToPage((list.meta?.current_page || 1) - 1)"
                        >
                            السابق
                        </button>
                        <span>
                            {{ list.meta?.total ?? 0 }} منتج — صفحة {{ list.meta?.current_page ?? 1 }} من
                            {{ list.meta?.last_page ?? 1 }}
                        </span>
                        <button
                            type="button"
                            class="rounded-lg border border-slate-200 px-3 py-1.5 font-semibold text-slate-600 disabled:opacity-40"
                            :disabled="(list.meta?.current_page || 1) >= (list.meta?.last_page || 1) || listLoading"
                            @click="goToPage((list.meta?.current_page || 1) + 1)"
                        >
                            التالي
                        </button>
                    </div>
                </section>
            </aside>

            <main class="min-w-0">
                <div v-if="detailLoading" class="rounded-2xl border border-slate-200 bg-white p-10 text-center text-sm text-slate-500 shadow-sm">
                    جاري تحميل تفاصيل المنتج...
                </div>

                <div v-else-if="detailError" class="rounded-2xl border border-rose-200 bg-rose-50 p-6 text-sm text-rose-800">
                    {{ detailError }}
                </div>

                <section
                    v-else-if="detail"
                    class="space-y-5 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6"
                >
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="text-lg font-bold text-slate-900">منتج #{{ detail.product.id }}</h2>
                                <span
                                    :class="[
                                        'rounded-full px-3 py-1 text-xs font-semibold',
                                        statusClass(detail.product.status),
                                    ]"
                                >
                                    {{ statusLabel(detail.product.status) }}
                                </span>
                                <span
                                    v-if="detail.product.duplicate_sku"
                                    class="rounded-full bg-rose-100 px-2.5 py-1 text-[11px] font-semibold text-rose-700"
                                >
                                    SKU مكرر — راجعه قبل الاعتماد
                                </span>
                            </div>
                            <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-slate-500" dir="ltr">
                                <span v-if="detail.product.sku">SKU: {{ detail.product.sku }}</span>
                                <span v-if="detail.product.productid">Product ID: {{ detail.product.productid }}</span>
                                <span v-if="detail.product.barcode">Barcode: {{ detail.product.barcode }}</span>
                                <span v-if="detail.product.row_number">Row: {{ detail.product.row_number }}</span>
                                <span v-if="detail.product.confidence !== null">
                                    Confidence: {{ formatConfidence(detail.product.confidence) }}
                                </span>
                            </div>
                            <p v-if="detail.product.needs_review_reason" class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                                سبب المراجعة: {{ detail.product.needs_review_reason }}
                            </p>
                            <p v-if="detail.product.match_reason" class="mt-2 text-xs text-slate-500">
                                {{ detail.product.match_reason }}
                            </p>
                            <p v-if="detail.product.is_api_error && detail.product.error_message" class="mt-2 break-words rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-800">
                                خطأ API: {{ detail.product.error_message }}
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <button
                                type="button"
                                class="rounded-xl bg-teal-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-700 disabled:cursor-not-allowed disabled:opacity-50"
                                :disabled="!dirty || saving || approving"
                                @click="saveProduct"
                            >
                                {{ saving ? 'جاري الحفظ...' : 'حفظ التعديلات' }}
                            </button>
                            <button
                                v-if="detail.product.status !== 'approved'"
                                type="button"
                                class="rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-50"
                                :disabled="approving || saving"
                                @click="approveProduct"
                            >
                                {{ approving ? 'جاري الاعتماد...' : 'اعتماد المنتج' }}
                            </button>
                            <button
                                v-else
                                type="button"
                                class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5 text-sm font-semibold text-amber-800 transition hover:bg-amber-100 disabled:opacity-50"
                                :disabled="approving"
                                @click="unapproveProduct"
                            >
                                {{ approving ? 'جاري الإلغاء...' : 'إلغاء الاعتماد' }}
                            </button>
                        </div>
                    </div>

                    <div v-if="saveError" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                        {{ saveError }}
                    </div>
                    <div v-if="saveMessage" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                        {{ saveMessage }}
                    </div>
                    <div v-if="approveError" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                        {{ approveError }}
                    </div>
                    <div v-if="approveMessage" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                        {{ approveMessage }}
                        <ul v-if="approveWarnings.length" class="mt-2 list-disc space-y-1 pr-5 text-xs text-amber-800">
                            <li v-for="(warning, index) in approveWarnings" :key="index">{{ warning }}</li>
                        </ul>
                    </div>

                    <div v-if="detail.review?.warnings?.length" class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        <div class="font-semibold">قبل الاعتماد لاحظ:</div>
                        <ul class="mt-1 list-disc space-y-1 pr-5 text-xs">
                            <li v-for="(warning, index) in detail.review.warnings" :key="index">{{ warning }}</li>
                        </ul>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 rounded-xl bg-slate-50 p-3">
                        <span class="text-xs font-semibold text-slate-600">أدوات الذكاء الاصطناعي:</span>
                        <button
                            type="button"
                            class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 transition hover:bg-slate-100 disabled:opacity-50"
                            :disabled="aiBusy"
                            @click="verifyImages"
                        >
                            {{ aiBusy ? 'جاري التشغيل...' : 'التحقق من الصور (Vision)' }}
                        </button>
                        <button
                            type="button"
                            class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 transition hover:bg-slate-100 disabled:opacity-50"
                            :disabled="aiBusy"
                            @click="generateText"
                        >
                            توليد النصوص (عربي/إنجليزي)
                        </button>
                        <span class="text-[11px] text-slate-500">
                            التوليد يعتمد على بيانات المنتج والمصادر المحفوظة فقط. آخر توليد:
                            {{ formatDate(detail.product.text_generated_at) }}
                        </span>
                    </div>
                    <div v-if="aiError" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                        {{ aiError }}
                    </div>
                    <div v-if="aiMessage" class="rounded-xl border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800">
                        {{ aiMessage }}
                    </div>

                    <div class="grid gap-4 lg:grid-cols-2">
                        <div class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                            <h3 class="text-sm font-semibold text-slate-700">البيانات الأصلية (الشيت / المرجع)</h3>
                            <dl class="mt-3 space-y-2.5 text-xs">
                                <div>
                                    <dt class="text-slate-500">الاسم بالإنجليزي</dt>
                                    <dd class="mt-0.5 font-medium text-slate-800" dir="auto">{{ originalValue('name_en') }}</dd>
                                </div>
                                <div>
                                    <dt class="text-slate-500">الاسم بالعربي</dt>
                                    <dd class="mt-0.5 font-medium text-slate-800" dir="auto">{{ originalValue('name_ar') }}</dd>
                                </div>
                                <div>
                                    <dt class="text-slate-500">الوصف المختصر بالإنجليزي</dt>
                                    <dd class="mt-0.5 whitespace-pre-line text-slate-700" dir="auto">{{ originalValue('short_description_en') }}</dd>
                                </div>
                                <div>
                                    <dt class="text-slate-500">الوصف المختصر بالعربي</dt>
                                    <dd class="mt-0.5 whitespace-pre-line text-slate-700" dir="auto">{{ originalValue('short_description_ar') }}</dd>
                                </div>
                                <div>
                                    <dt class="text-slate-500">الوصف بالإنجليزي</dt>
                                    <dd class="mt-0.5 whitespace-pre-line text-slate-700" dir="auto">{{ originalValue('description_en') }}</dd>
                                </div>
                                <div>
                                    <dt class="text-slate-500">الوصف بالعربي</dt>
                                    <dd class="mt-0.5 whitespace-pre-line text-slate-700" dir="auto">{{ originalValue('description_ar') }}</dd>
                                </div>
                                <div>
                                    <dt class="text-slate-500">MainImageLink</dt>
                                    <dd class="mt-0.5 break-all text-slate-700" dir="ltr">
                                        <a
                                            v-if="original.MainImageLink"
                                            :href="original.MainImageLink"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="text-teal-700 underline"
                                        >
                                            {{ original.MainImageLink }}
                                        </a>
                                        <span v-else>—</span>
                                    </dd>
                                </div>
                                <div class="grid grid-cols-2 gap-2 border-t border-slate-200 pt-2 text-[11px] text-slate-500">
                                    <div>Product ID: <span class="text-slate-700">{{ originalValue('productid') }}</span></div>
                                    <div>SKU: <span class="text-slate-700">{{ originalValue('sku') }}</span></div>
                                    <div>Quantity: <span class="text-slate-700">{{ originalValue('quantity') }}</span></div>
                                    <div>Unit: <span class="text-slate-700">{{ originalValue('measurement_unit') }}</span></div>
                                    <div>Collection: <span class="text-slate-700">{{ originalValue('collectionname') }}</span></div>
                                    <div>Vendor: <span class="text-slate-700">{{ originalValue('vendorname') }}</span></div>
                                </div>
                            </dl>
                        </div>

                        <div class="rounded-xl border border-teal-200 bg-teal-50/40 p-4">
                            <h3 class="text-sm font-semibold text-teal-800">البيانات الجديدة (قابلة للتعديل)</h3>
                            <div class="mt-3 space-y-3">
                                <div>
                                    <label class="text-xs font-semibold text-slate-700" for="review-name-en">الاسم بالإنجليزي</label>
                                    <input
                                        id="review-name-en"
                                        v-model="form.name_en"
                                        type="text"
                                        dir="ltr"
                                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                                    />
                                    <p v-if="fieldErrors.name_en" class="mt-1 text-xs text-rose-600">{{ fieldErrors.name_en[0] }}</p>
                                </div>
                                <div>
                                    <label class="text-xs font-semibold text-slate-700" for="review-name-ar">الاسم بالعربي</label>
                                    <input
                                        id="review-name-ar"
                                        v-model="form.name_ar"
                                        type="text"
                                        dir="auto"
                                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                                    />
                                    <p v-if="fieldErrors.name_ar" class="mt-1 text-xs text-rose-600">{{ fieldErrors.name_ar[0] }}</p>
                                </div>
                                <div>
                                    <label class="text-xs font-semibold text-slate-700" for="review-short-en">الوصف المختصر بالإنجليزي</label>
                                    <textarea
                                        id="review-short-en"
                                        v-model="form.short_description_en"
                                        rows="2"
                                        dir="ltr"
                                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                                    ></textarea>
                                    <p v-if="fieldErrors.short_description_en" class="mt-1 text-xs text-rose-600">{{ fieldErrors.short_description_en[0] }}</p>
                                </div>
                                <div>
                                    <label class="text-xs font-semibold text-slate-700" for="review-short-ar">الوصف المختصر بالعربي</label>
                                    <textarea
                                        id="review-short-ar"
                                        v-model="form.short_description_ar"
                                        rows="2"
                                        dir="auto"
                                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                                    ></textarea>
                                    <p v-if="fieldErrors.short_description_ar" class="mt-1 text-xs text-rose-600">{{ fieldErrors.short_description_ar[0] }}</p>
                                </div>
                                <div>
                                    <label class="text-xs font-semibold text-slate-700" for="review-desc-en">الوصف بالإنجليزي</label>
                                    <textarea
                                        id="review-desc-en"
                                        v-model="form.description_en"
                                        rows="4"
                                        dir="ltr"
                                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                                    ></textarea>
                                    <p v-if="fieldErrors.description_en" class="mt-1 text-xs text-rose-600">{{ fieldErrors.description_en[0] }}</p>
                                </div>
                                <div>
                                    <label class="text-xs font-semibold text-slate-700" for="review-desc-ar">الوصف بالعربي</label>
                                    <textarea
                                        id="review-desc-ar"
                                        v-model="form.description_ar"
                                        rows="4"
                                        dir="auto"
                                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                                    ></textarea>
                                    <p v-if="fieldErrors.description_ar" class="mt-1 text-xs text-rose-600">{{ fieldErrors.description_ar[0] }}</p>
                                </div>
                                <div>
                                    <label class="text-xs font-semibold text-slate-700" for="review-reference-url">رابط الصورة المرجعية (اختياري)</label>
                                    <input
                                        id="review-reference-url"
                                        v-model="referenceUrl"
                                        type="text"
                                        dir="ltr"
                                        placeholder="https://..."
                                        class="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                                    />
                                    <p v-if="fieldErrors.reference_image_url" class="mt-1 text-xs text-rose-600">{{ fieldErrors.reference_image_url[0] }}</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="border-t border-slate-100 pt-5">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h3 class="font-semibold text-slate-900">الصور ({{ keptImages.length }} جاهزة)</h3>
                                <p class="mt-1 text-xs text-slate-500">
                                    أول صورة هي الرئيسية. الترتيب والاختيار بيتحفظوا فورًا. الصور الجاهزة على خلفية بيضاء 1200×1200.
                                </p>
                            </div>
                            <div class="flex items-center gap-2">
                                <input
                                    ref="uploadInput"
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp,image/gif"
                                    class="hidden"
                                    @change="onUploadChange"
                                />
                                <button
                                    type="button"
                                    class="rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-50"
                                    :disabled="imageBusy"
                                    @click="chooseFile"
                                >
                                    {{ imageBusy ? 'جاري المعالجة...' : 'رفع صورة يدوي' }}
                                </button>
                            </div>
                        </div>

                        <div v-if="imageError" class="mt-3 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                            {{ imageError }}
                        </div>
                        <div v-if="imageMessage" class="mt-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                            {{ imageMessage }}
                        </div>

                        <div v-if="!keptImages.length" class="mt-4 rounded-xl border border-dashed border-slate-300 bg-slate-50 px-4 py-8 text-center text-sm text-slate-500">
                            مفيش صور جاهزة للمنتج ده. ارفع صورة يدوي أو اعمل معالجة من شاشة البحث.
                        </div>

                        <div v-else class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <div
                                v-for="(image, index) in keptImages"
                                :key="image.id"
                                class="overflow-hidden rounded-xl border bg-white"
                                :class="image.is_main ? 'border-teal-400 ring-2 ring-teal-100' : 'border-slate-200'"
                            >
                                <div class="relative aspect-square bg-white">
                                    <img :src="image.processed_url" alt="" class="h-full w-full object-contain" />
                                    <span
                                        v-if="image.is_main"
                                        class="absolute right-2 top-2 rounded-full bg-teal-600 px-2 py-0.5 text-[10px] font-semibold text-white"
                                    >
                                        الرئيسية
                                    </span>
                                    <span
                                        v-if="image.needs_review"
                                        class="absolute left-2 top-2 rounded-full bg-amber-500 px-2 py-0.5 text-[10px] font-semibold text-white"
                                    >
                                        تحتاج مراجعة
                                    </span>
                                    <span
                                        v-if="image.is_manual"
                                        class="absolute bottom-2 right-2 rounded-full bg-slate-800/80 px-2 py-0.5 text-[10px] font-semibold text-white"
                                    >
                                        رفع يدوي
                                    </span>
                                </div>
                                <div class="space-y-2 border-t border-slate-100 p-3 text-xs text-slate-600">
                                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                        <span>الثقة: {{ formatConfidence(image.match_confidence) }}</span>
                                        <span v-if="image.width && image.height" class="text-slate-400" dir="ltr">
                                            {{ image.width }}×{{ image.height }}
                                        </span>
                                    </div>
                                    <div v-if="image.review_note" class="text-amber-700">{{ image.review_note }}</div>
                                    <div v-if="image.match_reason" class="text-slate-500">{{ image.match_reason }}</div>
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <button
                                            v-if="!image.is_main"
                                            type="button"
                                            class="rounded-lg bg-teal-600 px-2.5 py-1 text-[11px] font-semibold text-white transition hover:bg-teal-700 disabled:opacity-50"
                                            :disabled="imageBusy"
                                            @click="setMainImage(image)"
                                        >
                                            تعيين كرئيسية
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded-lg border border-slate-200 px-2 py-1 text-[11px] font-semibold text-slate-600 transition hover:bg-slate-50 disabled:opacity-40"
                                            :disabled="imageBusy || index === 0"
                                            @click="moveImage(image, -1)"
                                        >
                                            ↑ أعلى
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded-lg border border-slate-200 px-2 py-1 text-[11px] font-semibold text-slate-600 transition hover:bg-slate-50 disabled:opacity-40"
                                            :disabled="imageBusy || index === keptImages.length - 1"
                                            @click="moveImage(image, 1)"
                                        >
                                            ↓ أسفل
                                        </button>
                                        <button
                                            type="button"
                                            class="rounded-lg border border-rose-200 px-2 py-1 text-[11px] font-semibold text-rose-600 transition hover:bg-rose-50 disabled:opacity-40"
                                            :disabled="imageBusy"
                                            @click="deleteImage(image)"
                                        >
                                            حذف
                                        </button>
                                        <a
                                            v-if="image.original_url"
                                            :href="image.original_url"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="text-[11px] font-semibold text-slate-500 underline"
                                        >
                                            الأصل
                                        </a>
                                        <a
                                            v-if="image.source_page_url || image.source_url"
                                            :href="image.source_page_url || image.source_url"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="text-[11px] font-semibold text-slate-500 underline"
                                        >
                                            المصدر
                                        </a>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <details v-if="inactiveImages.length" class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3">
                            <summary class="cursor-pointer text-xs font-semibold text-slate-600">
                                صور مرفوضة / فشلت ({{ inactiveImages.length }})
                            </summary>
                            <div class="mt-3 space-y-2">
                                <div
                                    v-for="image in inactiveImages"
                                    :key="image.id"
                                    class="flex flex-wrap items-start justify-between gap-2 rounded-lg border border-slate-200 bg-white p-2.5 text-xs"
                                >
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600">
                                                #{{ image.id }} — {{ image.status }}
                                            </span>
                                            <span v-if="image.provider" class="text-slate-400">{{ image.provider }}</span>
                                            <span v-if="image.is_manual" class="text-indigo-600">رفع يدوي</span>
                                        </div>
                                        <div v-if="image.title || image.source_url" class="mt-1 break-all text-slate-500" dir="ltr">
                                            {{ image.title || image.source_url }}
                                        </div>
                                        <div v-if="image.rejection_reason" class="mt-1 break-words text-rose-700">
                                            {{ image.rejection_reason }}
                                        </div>
                                    </div>
                                    <button
                                        type="button"
                                        class="rounded-lg border border-rose-200 px-2 py-1 text-[11px] font-semibold text-rose-600 transition hover:bg-rose-50 disabled:opacity-40"
                                        :disabled="imageBusy"
                                        @click="deleteImage(image)"
                                    >
                                        حذف
                                    </button>
                                </div>
                            </div>
                        </details>
                    </div>

                    <div class="border-t border-slate-100 pt-5">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="font-semibold text-slate-900">المصادر ({{ detail.sources.length }})</h3>
                            <div v-if="detail.product.text_sources?.length" class="text-[11px] text-slate-500">
                                مصادر مستخدمة في آخر توليد نصوص: {{ detail.product.text_sources.length }}
                            </div>
                        </div>

                        <div v-if="!detail.sources.length" class="mt-3 text-sm text-slate-500">
                            مفيش مصادر محفوظة لهذا المنتج.
                        </div>

                        <div v-else class="mt-3 max-h-80 space-y-2 overflow-y-auto pl-1">
                            <div
                                v-for="source in detail.sources"
                                :key="source.id"
                                class="rounded-xl border border-slate-200 p-3 text-xs"
                            >
                                <div class="flex flex-wrap items-center gap-2">
                                    <a
                                        :href="source.url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="font-semibold text-teal-700 underline"
                                        dir="ltr"
                                    >
                                        {{ source.title || source.url }}
                                    </a>
                                    <span v-if="usedSourceUrls.has(source.url)" class="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700">
                                        مستخدم في النصوص
                                    </span>
                                    <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-500">
                                        {{ source.provider || 'source' }}{{ source.source_type ? ' / ' + source.source_type : '' }}
                                    </span>
                                </div>
                                <div v-if="source.snippet" class="mt-1.5 break-words text-slate-600" dir="auto">
                                    {{ source.snippet }}
                                </div>
                                <div class="mt-1 break-all text-[10px] text-slate-400" dir="ltr">{{ source.url }}</div>
                            </div>
                        </div>
                    </div>
                </section>

                <div v-else class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center text-sm text-slate-500">
                    اختار منتج من القائمة عشان تبدأ المراجعة.
                </div>
            </main>
        </div>
    </div>
</template>
