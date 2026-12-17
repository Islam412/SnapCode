<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api';

const route = useRoute();
const router = useRouter();

const batches = ref([]);
const batchesLoading = ref(false);
const selectedBatchId = ref(null);
const detail = ref(null);
const loading = ref(false);
const errorMessage = ref('');
const actionMessage = ref('');
const actionError = ref('');
const actionBusy = ref(false);

let pollTimer = null;

const batchStatusLabels = {
    uploaded: 'مرفوعة (لسه ما اتبدأتش)',
    queued: 'في الطابور',
    running: 'جاري المعالجة',
    paused: 'موقوفة مؤقتًا',
    completed: 'خلصت',
    failed: 'فشلت',
};

const batchStatusClasses = {
    uploaded: 'bg-slate-100 text-slate-600',
    queued: 'bg-sky-50 text-sky-700',
    running: 'bg-teal-50 text-teal-700',
    paused: 'bg-amber-50 text-amber-700',
    completed: 'bg-emerald-50 text-emerald-700',
    failed: 'bg-rose-50 text-rose-700',
};

const productStatusLabels = {
    pending: 'في الانتظار',
    processing: 'جاري المعالجة',
    needs_review: 'يحتاج مراجعة',
    not_found: 'مفيش نتائج',
    failed: 'فشل',
    approved: 'معتمد',
};

const productStatusClasses = {
    pending: 'bg-slate-100 text-slate-600',
    processing: 'bg-sky-50 text-sky-700',
    needs_review: 'bg-amber-50 text-amber-700',
    not_found: 'bg-slate-100 text-slate-600',
    failed: 'bg-rose-50 text-rose-700',
    approved: 'bg-emerald-50 text-emerald-700',
};

const progress = computed(() => detail.value?.progress || {});
const isActive = computed(() => ['queued', 'running'].includes(detail.value?.status));
const canPause = computed(() => ['queued', 'running'].includes(detail.value?.status));
const canResume = computed(() => detail.value?.status === 'paused');
const percent = computed(() => {
    const value = Number(progress.value.percent || 0);
    return Math.max(0, Math.min(100, Number.isFinite(value) ? value : 0));
});

const cards = computed(() => {
    const p = progress.value;
    return [
        {
            label: 'المختار للمعالجة',
            value: p.selected_rows ?? 0,
            hint: `إجمالي صفوف الملف: ${detail.value?.total_rows ?? 0}`,
            tone: 'text-slate-900',
        },
        { label: 'تم', value: p.done ?? 0, hint: `${percent.value}% من المختار`, tone: 'text-teal-700' },
        { label: 'يحتاج مراجعة', value: p.needs_review ?? 0, hint: 'مستني مراجعة واعتماد', tone: 'text-amber-700' },
        { label: 'معتمد', value: p.approved ?? 0, hint: 'خلص واتعتمد', tone: 'text-emerald-700' },
        { label: 'مفيش نتائج', value: p.not_found ?? 0, hint: 'بحث بدون نتائج', tone: 'text-slate-600' },
        { label: 'فشل', value: p.failed ?? 0, hint: 'أخطاء API أو معالجة', tone: 'text-rose-700' },
        { label: 'في الانتظار / جاري', value: (p.pending ?? 0) + (p.processing ?? 0), hint: `${p.pending ?? 0} انتظار / ${p.processing ?? 0} جاري`, tone: 'text-sky-700' },
    ];
});

function batchStatusLabel(status) {
    return batchStatusLabels[status] || status || '—';
}

function batchStatusClass(status) {
    return batchStatusClasses[status] || 'bg-slate-100 text-slate-600';
}

function productStatusLabel(status) {
    return productStatusLabels[status] || status || '—';
}

function productStatusClass(status) {
    return productStatusClasses[status] || 'bg-slate-100 text-slate-600';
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

function formatCost(value) {
    const number = Number(value || 0);
    return `$${number.toFixed(number > 0 && number < 0.01 ? 6 : 4)}`;
}

function formatConfidence(value) {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    return Number(value).toFixed(3);
}

function stopPolling() {
    if (pollTimer !== null) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
}

function startPolling() {
    stopPolling();
    if (!isActive.value || !selectedBatchId.value) {
        return;
    }
    pollTimer = setInterval(() => {
        if (isActive.value && selectedBatchId.value) {
            loadDetail(selectedBatchId.value, true);
            loadBatches(true);
        }
    }, 2500);
}

async function loadBatches(silent = false) {
    if (!silent) {
        batchesLoading.value = true;
    }
    try {
        const payload = await api('/api/imports');
        batches.value = payload.data || [];
    } catch (error) {
        if (!silent) {
            errorMessage.value = error.message || 'تعذر تحميل الدفعات.';
        }
    } finally {
        if (!silent) {
            batchesLoading.value = false;
        }
    }
}

async function loadDetail(batchId, silent = false) {
    if (!batchId) {
        detail.value = null;
        return;
    }

    if (!silent) {
        loading.value = true;
        errorMessage.value = '';
    }

    try {
        detail.value = await api(`/api/imports/${batchId}`);
        if (!silent) {
            actionError.value = '';
        }
    } catch (error) {
        if (!silent) {
            errorMessage.value = error.message || 'تعذر تحميل حالة الدفعة.';
            detail.value = null;
        }
    } finally {
        if (!silent) {
            loading.value = false;
        }
    }

    startPolling();
}

function selectBatch(id) {
    const numeric = Number(id);
    if (!numeric) {
        selectedBatchId.value = null;
        detail.value = null;
        return;
    }

    selectedBatchId.value = numeric;
    actionMessage.value = '';
    actionError.value = '';
    loadDetail(numeric);

    if (String(route.query.batch || '') !== String(numeric)) {
        router.replace({ path: '/progress', query: { batch: numeric } });
    }
}

function onSelectChange(event) {
    selectBatch(event.target.value);
}

async function pauseBatch() {
    if (!selectedBatchId.value) {
        return;
    }
    actionBusy.value = true;
    actionMessage.value = '';
    actionError.value = '';
    try {
        const payload = await api(`/api/imports/${selectedBatchId.value}/pause`, { method: 'POST' });
        detail.value = payload;
        actionMessage.value = payload.message || 'تم إيقاف الدفعة مؤقتًا.';
        await loadBatches(true);
    } catch (error) {
        actionError.value = error.message || 'تعذر إيقاف الدفعة.';
    } finally {
        actionBusy.value = false;
        startPolling();
    }
}

async function resumeBatch() {
    if (!selectedBatchId.value) {
        return;
    }
    actionBusy.value = true;
    actionMessage.value = '';
    actionError.value = '';
    try {
        const payload = await api(`/api/imports/${selectedBatchId.value}/resume`, { method: 'POST' });
        detail.value = payload;
        actionMessage.value = payload.message || 'تم استكمال الدفعة.';
        await loadBatches(true);
    } catch (error) {
        actionError.value = error.message || 'تعذر استكمال الدفعة.';
    } finally {
        actionBusy.value = false;
        startPolling();
    }
}

function refreshNow() {
    if (selectedBatchId.value) {
        loadDetail(selectedBatchId.value);
        loadBatches(true);
    } else {
        loadBatches();
    }
}

watch(
    () => route.query.batch,
    (value) => {
        if (value !== undefined && value !== null && String(value) !== String(selectedBatchId.value || '')) {
            selectBatch(value);
        }
    }
);

onMounted(async () => {
    await loadBatches();
    const fromQuery = Number(route.query.batch);
    if (fromQuery) {
        selectedBatchId.value = fromQuery;
        await loadDetail(fromQuery);
    } else if (batches.value.length) {
        selectBatch(batches.value[0].id);
    }
});

onBeforeUnmount(stopPolling);
</script>

<template>
    <div class="space-y-6">
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-bold text-slate-900">متابعة التقدم</h1>
                <p class="mt-1 text-sm text-slate-500">
                    إجمالي الصفوف، تم، يحتاج مراجعة، فشل، وعدد استدعاءات الـ API المستخدمة والتكلفة التقديرية.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <select
                    class="min-w-56 rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-100"
                    :value="selectedBatchId || ''"
                    :disabled="!batches.length || actionBusy"
                    @change="onSelectChange"
                >
                    <option v-if="!batches.length" value="">مفيش دفعات</option>
                    <option v-for="item in batches" :key="item.id" :value="item.id">
                        #{{ item.id }} — {{ item.original_filename }} ({{ batchStatusLabel(item.status) }})
                    </option>
                </select>
                <button
                    type="button"
                    class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50"
                    :disabled="loading || batchesLoading"
                    @click="refreshNow"
                >
                    تحديث الآن
                </button>
            </div>
        </header>

        <div v-if="errorMessage" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
            {{ errorMessage }}
        </div>

        <section v-if="!selectedBatchId && !loading" class="rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center">
            <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-teal-50 text-2xl">📊</div>
            <h2 class="mt-4 font-semibold text-slate-800">مفيش دفعات لسه</h2>
            <p class="mt-2 text-sm text-slate-500">ارفع ملف Excel الأول عشان تبدأ المعالجة وتتابع التقدم من هنا.</p>
            <RouterLink
                to="/upload"
                class="mt-4 inline-flex rounded-xl bg-teal-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-700"
            >
                الذهاب لشاشة الرفع
            </RouterLink>
        </section>

        <template v-else-if="detail">
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-lg font-bold text-slate-900">دفعة #{{ detail.id }}</h2>
                            <span
                                class="inline-flex items-center rounded-full px-3 py-1 text-xs font-semibold"
                                :class="batchStatusClass(detail.status)"
                            >
                                {{ batchStatusLabel(detail.status) }}
                            </span>
                        </div>
                        <p class="mt-1 text-sm text-slate-500">
                            {{ detail.original_filename }}
                            — بدء المعالجة: {{ formatDate(detail.started_at) }}
                            — خلصت: {{ formatDate(detail.finished_at) }}
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            v-if="canPause"
                            type="button"
                            class="rounded-xl bg-amber-500 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-amber-600 disabled:opacity-60"
                            :disabled="actionBusy"
                            @click="pauseBatch"
                        >
                            {{ actionBusy ? 'جاري الإيقاف...' : 'إيقاف مؤقت' }}
                        </button>
                        <button
                            v-if="canResume"
                            type="button"
                            class="rounded-xl bg-teal-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-700 disabled:opacity-60"
                            :disabled="actionBusy"
                            @click="resumeBatch"
                        >
                            {{ actionBusy ? 'جاري الاستكمال...' : 'استكمال المعالجة' }}
                        </button>
                        <RouterLink
                            to="/review"
                            class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-50"
                        >
                            فتح المراجعة
                        </RouterLink>
                    </div>
                </div>

                <div
                    v-if="actionMessage"
                    class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
                >
                    {{ actionMessage }}
                </div>
                <div v-if="actionError" class="mt-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
                    {{ actionError }}
                </div>

                <div class="mt-5">
                    <div class="flex items-center justify-between text-xs font-semibold text-slate-600">
                        <span>نسبة الإنجاز: {{ percent }}%</span>
                        <span>{{ progress.done ?? 0 }} من {{ progress.selected_rows ?? 0 }}</span>
                    </div>
                    <div class="mt-2 h-3 w-full overflow-hidden rounded-full bg-slate-100">
                        <div
                            class="h-full rounded-full bg-teal-500 transition-all duration-500"
                            :style="{ width: percent + '%' }"
                        ></div>
                    </div>
                </div>

                <div
                    v-if="isActive"
                    class="mt-4 rounded-xl border border-sky-200 bg-sky-50 px-4 py-3 text-xs leading-relaxed text-sky-800"
                >
                    المعالجة بتتم في الخلفية على الطابور (Queue: database). تأكد إن الـ worker شغال:
                    <code class="rounded bg-white px-1.5 py-0.5 font-mono text-[11px]">php artisan queue:work</code>
                    — الصفحة دي بتتحدث تلقائيًا كل شوية.
                </div>
            </section>

            <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <div
                    v-for="card in cards"
                    :key="card.label"
                    class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm"
                >
                    <div class="text-sm text-slate-500">{{ card.label }}</div>
                    <div class="mt-2 text-2xl font-bold" :class="card.tone">{{ card.value }}</div>
                    <div class="mt-1 text-[11px] text-slate-400">{{ card.hint }}</div>
                </div>
            </section>

            <section class="grid gap-4 sm:grid-cols-2">
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-center gap-2 text-sm text-slate-500">
                        <span>🔌</span>
                        <span>استدعاءات الـ API المستخدمة (تقديري)</span>
                    </div>
                    <div class="mt-2 text-3xl font-bold text-slate-900">{{ progress.estimated_api_calls ?? 0 }}</div>
                    <div class="mt-1 text-[11px] text-slate-400">
                        عدد سجلات الاستخدام: {{ progress.api_usage_records ?? 0 }} (يشمل الاستدعاءات الفاشلة، والكاش مش بيتحسب)
                    </div>
                </div>
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <div class="flex items-center gap-2 text-sm text-slate-500">
                        <span>💰</span>
                        <span>التكلفة التقديرية</span>
                    </div>
                    <div class="mt-2 text-3xl font-bold text-slate-900">{{ formatCost(progress.estimated_cost_usd) }}</div>
                    <div class="mt-1 text-[11px] text-slate-400">
                        تقدير تقريبي حسب أسعار Serper وGemini المضبوطة في الإعدادات — مش فاتورة فعلية.
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-base font-bold text-slate-800">آخر المنتجات اللي اتحدثت في الدفعة</h2>
                    <RouterLink
                        to="/review"
                        class="text-sm font-semibold text-teal-700 hover:text-teal-800"
                    >
                        مراجعة المنتجات المحتاجة مراجعة ←
                    </RouterLink>
                </div>

                <p v-if="!(detail.recent_products || []).length" class="mt-3 text-sm text-slate-500">
                    لسه مفيش منتجات اتعالجت في الدفعة دي.
                </p>

                <div v-else class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-slate-50 text-xs text-slate-500">
                            <tr>
                                <th class="px-3 py-2 text-right font-semibold">صف</th>
                                <th class="px-3 py-2 text-right font-semibold">SKU</th>
                                <th class="px-3 py-2 text-right font-semibold">الاسم</th>
                                <th class="px-3 py-2 text-right font-semibold">الحالة</th>
                                <th class="px-3 py-2 text-right font-semibold">الثقة</th>
                                <th class="px-3 py-2 text-right font-semibold">ملاحظة / سبب</th>
                                <th class="px-3 py-2 text-right font-semibold"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="product in detail.recent_products" :key="product.id" class="border-t border-slate-100">
                                <td class="px-3 py-2 text-slate-500">{{ product.row_number ?? '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 font-mono text-xs text-slate-600">{{ product.sku || '—' }}</td>
                                <td class="max-w-xs px-3 py-2">
                                    <div class="truncate font-medium text-slate-800" :title="product.name_en || ''">
                                        {{ product.name_en || '—' }}
                                    </div>
                                    <div class="truncate text-xs text-slate-500" :title="product.name_ar || ''">
                                        {{ product.name_ar || '—' }}
                                    </div>
                                </td>
                                <td class="whitespace-nowrap px-3 py-2">
                                    <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="productStatusClass(product.status)">
                                        {{ productStatusLabel(product.status) }}
                                    </span>
                                </td>
                                <td class="px-3 py-2 text-slate-600">{{ formatConfidence(product.confidence) }}</td>
                                <td class="max-w-xs truncate px-3 py-2 text-xs text-slate-500" :title="product.needs_review_reason || ''">
                                    {{ product.needs_review_reason || '—' }}
                                </td>
                                <td class="px-3 py-2 text-left">
                                    <RouterLink
                                        :to="{ path: '/review', query: { product: product.id } }"
                                        class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                    >
                                        مراجعة
                                    </RouterLink>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>

        <section v-else-if="loading" class="rounded-2xl border border-slate-200 bg-white p-10 text-center text-sm text-slate-500 shadow-sm">
            جاري تحميل حالة الدفعة...
        </section>
    </div>
</template>
