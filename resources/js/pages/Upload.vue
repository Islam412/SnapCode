<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api';

const router = useRouter();

const fileInput = ref(null);
const selectedFile = ref(null);

const uploading = ref(false);
const savingMapping = ref(false);
const starting = ref(false);
const errorMessage = ref('');
const successMessage = ref('');
const fieldErrors = ref({});

const batch = ref(null);
const mapping = reactive({});
const mappingTargets = ref([]);
const headers = ref([]);
const preview = ref([]);

const startMode = ref('sample');
const sampleLimit = ref(20);

const batches = ref([]);
const batchesLoading = ref(false);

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

const availableHeaders = computed(() => headers.value || []);

const mappedCount = computed(() =>
    Object.values(mapping).filter((value) => value !== '' && value !== null && value !== undefined).length,
);

const selectedHeaderCount = computed(() => {
    if (!batch.value) {
        return 0;
    }
    if (startMode.value === 'all') {
        return batch.value.total_rows;
    }
    const limit = Number(sampleLimit.value);
    if (!Number.isFinite(limit) || limit < 1) {
        return 0;
    }
    return Math.min(Math.floor(limit), batch.value.total_rows);
});

function statusLabel(status) {
    return batchStatusLabels[status] || status || '—';
}

function statusClass(status) {
    return batchStatusClasses[status] || 'bg-slate-100 text-slate-600';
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

function resetMessages() {
    errorMessage.value = '';
    successMessage.value = '';
    fieldErrors.value = {};
}

function firstError(error) {
    const errors = error?.errors || {};
    const keys = Object.keys(errors);
    if (keys.length) {
        const value = errors[keys[0]];
        if (Array.isArray(value) && value.length) {
            return value[0];
        }
        if (typeof value === 'string') {
            return value;
        }
    }
    return error?.message || 'حدث خطأ غير متوقع.';
}

function applyBatch(payload) {
    batch.value = payload;
    const incomingHeaders = Array.isArray(payload.headers) ? payload.headers : [];
    headers.value = incomingHeaders;
    preview.value = Array.isArray(payload.preview) ? payload.preview : [];
    mappingTargets.value = Array.isArray(payload.mapping_targets) ? payload.mapping_targets : [];

    for (const key of Object.keys(mapping)) {
        delete mapping[key];
    }
    for (const target of mappingTargets.value) {
        const value = payload.column_mapping?.[target.target] ?? '';
        mapping[target.target] = incomingHeaders.includes(value) ? value : '';
    }

    sampleLimit.value = Math.min(20, Math.max(1, payload.total_rows || 1));
    startMode.value = payload.total_rows > 20 ? 'sample' : 'all';
}

function mappingPayload() {
    const result = {};
    for (const target of mappingTargets.value) {
        const value = mapping[target.target];
        result[target.target] = value === '' || value === undefined ? null : value;
    }
    return result;
}

function fileName() {
    return selectedFile.value?.name || '';
}

function onFileChange(event) {
    const file = event.target.files?.[0] || null;
    selectedFile.value = file;
    batch.value = null;
    resetMessages();
}

async function loadBatches() {
    batchesLoading.value = true;
    try {
        const payload = await api('/api/imports');
        batches.value = payload.data || [];
    } catch {
        // The upload screen still works even if the history list fails.
    } finally {
        batchesLoading.value = false;
    }
}

async function upload() {
    resetMessages();

    if (!selectedFile.value) {
        errorMessage.value = 'اختار ملف Excel أولًا (xlsx / xls / csv).';
        return;
    }

    uploading.value = true;

    try {
        const formData = new FormData();
        formData.append('file', selectedFile.value);

        const payload = await api('/api/imports', {
            method: 'POST',
            body: formData,
        });

        applyBatch(payload);
        successMessage.value = payload.message || 'تم رفع الملف وقراءة المعاينة.';
        await loadBatches();
    } catch (error) {
        errorMessage.value = firstError(error);
        fieldErrors.value = error.errors || {};
    } finally {
        uploading.value = false;
    }
}

async function saveMapping() {
    if (!batch.value) {
        return;
    }

    resetMessages();
    savingMapping.value = true;

    try {
        const payload = await api(`/api/imports/${batch.value.id}`, {
            method: 'PUT',
            body: { column_mapping: mappingPayload() },
        });

        applyBatch(payload);
        successMessage.value = payload.message || 'تم حفظ ربط الأعمدة.';
    } catch (error) {
        errorMessage.value = firstError(error);
        fieldErrors.value = error.errors || {};
    } finally {
        savingMapping.value = false;
    }
}

async function startProcessing() {
    if (!batch.value) {
        return;
    }

    resetMessages();

    const total = batch.value.total_rows;
    const body = { column_mapping: mappingPayload() };

    if (startMode.value === 'sample') {
        const limit = Number(sampleLimit.value);
        if (!Number.isFinite(limit) || !Number.isInteger(limit) || limit < 1 || limit > total) {
            errorMessage.value = `عدد الصفوف لازم يكون رقم صحيح بين 1 و ${total}.`;
            return;
        }
        body.limit = limit;
    }

    starting.value = true;

    try {
        const payload = await api(`/api/imports/${batch.value.id}/start`, {
            method: 'POST',
            body,
        });

        await router.push({ path: '/progress', query: { batch: payload.id } });
    } catch (error) {
        errorMessage.value = firstError(error);
        fieldErrors.value = error.errors || {};
    } finally {
        starting.value = false;
    }
}

function openBatch(id) {
    router.push({ path: '/progress', query: { batch: id } });
}

async function resumeUpload() {
    if (!batch.value) {
        return;
    }

    resetMessages();
    try {
        const payload = await api(`/api/imports/${batch.value.id}/resume`, { method: 'POST' });
        applyBatch(payload);
        successMessage.value = payload.message || 'تم استكمال الدفعة.';
    } catch (error) {
        errorMessage.value = firstError(error);
    }
}

onMounted(loadBatches);
</script>

<template>
    <div class="space-y-6">
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-bold text-slate-900">رفع ملف Excel</h1>
                <p class="mt-1 text-sm text-slate-500">
                    ارفع الشيت، راجع المعاينة وربط الأعمدة، اختار عدد الصفوف (تجربة أولًا) وبعدها ابدأ المعالجة.
                </p>
            </div>
            <button
                type="button"
                class="rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 disabled:opacity-60"
                :disabled="batchesLoading"
                @click="loadBatches"
            >
                {{ batchesLoading ? 'جاري التحديث...' : 'تحديث قائمة الدفعات' }}
            </button>
        </header>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-base font-bold text-slate-800">1. اختيار الملف</h2>
            <p class="mt-1 text-xs text-slate-500">
                الصيغ المدعومة: xlsx / xls / csv — أول شيت هو اللي بيتقرأ، وأول صف لازم يكون عناوين الأعمدة.
                الباركود اختياري: لو مفيش عمود باركود البحث هيعتمد على الاسم.
            </p>

            <div class="mt-4 flex flex-wrap items-center gap-3">
                <input
                    ref="fileInput"
                    type="file"
                    accept=".xlsx,.xls,.csv"
                    class="block w-full max-w-md cursor-pointer rounded-xl border border-slate-300 bg-slate-50 px-3 py-2 text-sm text-slate-700 file:mr-3 file:rounded-lg file:border-0 file:bg-teal-600 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-white hover:file:bg-teal-700"
                    :disabled="uploading"
                    @change="onFileChange"
                />
                <button
                    type="button"
                    class="rounded-xl bg-teal-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-700 disabled:cursor-not-allowed disabled:opacity-60"
                    :disabled="uploading || !selectedFile"
                    @click="upload"
                >
                    {{ uploading ? 'جاري الرفع والقراءة...' : 'رفع وقراءة المعاينة' }}
                </button>
                <span v-if="selectedFile" class="text-xs text-slate-500">{{ fileName() }}</span>
            </div>

            <div
                v-if="errorMessage"
                class="mt-4 rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700"
            >
                {{ errorMessage }}
                <ul v-if="Object.keys(fieldErrors).length" class="mt-1 list-inside list-disc text-xs">
                    <li v-for="(messages, field) in fieldErrors" :key="field">
                        {{ Array.isArray(messages) ? messages.join(' ') : messages }}
                    </li>
                </ul>
            </div>
            <div
                v-if="successMessage"
                class="mt-4 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700"
            >
                {{ successMessage }}
            </div>
        </section>

        <template v-if="batch">
            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h2 class="text-base font-bold text-slate-800">2. معاينة الملف</h2>
                        <p class="mt-1 text-xs text-slate-500">
                            الملف: <span class="font-semibold text-slate-700">{{ batch.original_filename }}</span>
                            — عدد صفوف البيانات: <span class="font-semibold text-slate-700">{{ batch.total_rows }}</span>
                            — عدد الأعمدة: <span class="font-semibold text-slate-700">{{ availableHeaders.length }}</span>
                        </p>
                    </div>
                    <span
                        class="inline-flex items-center rounded-full px-3 py-1 text-xs font-semibold"
                        :class="statusClass(batch.status)"
                    >
                        {{ statusLabel(batch.status) }}
                    </span>
                </div>

                <div class="mt-4 max-h-96 overflow-auto rounded-xl border border-slate-200">
                    <table class="min-w-full text-xs">
                        <thead class="sticky top-0 bg-slate-100 text-slate-600">
                            <tr>
                                <th class="whitespace-nowrap border-b border-slate-200 px-2 py-2 text-right font-semibold">
                                    صف
                                </th>
                                <th
                                    v-for="header in availableHeaders"
                                    :key="header"
                                    class="whitespace-nowrap border-b border-slate-200 px-3 py-2 text-right font-semibold"
                                >
                                    {{ header }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in preview" :key="row.row_number" class="odd:bg-white even:bg-slate-50">
                                <td class="whitespace-nowrap border-b border-slate-100 px-2 py-2 text-slate-400">
                                    {{ row.row_number }}
                                </td>
                                <td
                                    v-for="header in availableHeaders"
                                    :key="header"
                                    class="max-w-xs truncate whitespace-nowrap border-b border-slate-100 px-3 py-2 text-slate-700"
                                    :title="row.values?.[header] || ''"
                                >
                                    {{ row.values?.[header] || '—' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 text-[11px] text-slate-400">
                    المعاينة بتعرض أول {{ preview.length }} صف من البيانات، ورقم الصف هو رقمه في الشيت (أول صف بيانات = 2).
                </p>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-base font-bold text-slate-800">3. ربط الأعمدة</h2>
                        <p class="mt-1 text-xs text-slate-500">
                            تم اكتشاف {{ mappedCount }} ربط تلقائيًا. عدّل أي عمود أو سيبه "بدون ربط" لو مش موجود في الملف.
                            <span class="font-semibold text-slate-700">MainImageLink</span> هو الصورة المرجعية المستخدمة في التحقق.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="rounded-xl border border-teal-600 bg-white px-4 py-2 text-sm font-semibold text-teal-700 transition hover:bg-teal-50 disabled:opacity-60"
                        :disabled="savingMapping || starting"
                        @click="saveMapping"
                    >
                        {{ savingMapping ? 'جاري الحفظ...' : 'حفظ ربط الأعمدة' }}
                    </button>
                </div>

                <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <label
                        v-for="target in mappingTargets"
                        :key="target.target"
                        class="block rounded-xl border border-slate-200 bg-slate-50 p-3"
                    >
                        <span class="block text-xs font-semibold text-slate-700">{{ target.label }}</span>
                        <span class="mt-0.5 block font-mono text-[10px] text-slate-400">{{ target.target }}</span>
                        <select
                            v-model="mapping[target.target]"
                            class="mt-2 w-full rounded-lg border border-slate-300 bg-white px-2.5 py-2 text-sm text-slate-700 focus:border-teal-500 focus:outline-none focus:ring-2 focus:ring-teal-100"
                        >
                            <option value="">بدون ربط</option>
                            <option v-for="header in availableHeaders" :key="header" :value="header">
                                {{ header }}
                            </option>
                        </select>
                    </label>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="text-base font-bold text-slate-800">4. اختيار الصفوف وبدء المعالجة</h2>
                <p class="mt-1 text-xs text-slate-500">
                    جرّب الأول عدد صغير من الصفوف (مثل 20) وشوف النتائج والتكلفة في شاشة المتابعة قبل تشغيل الملف كله.
                </p>

                <div class="mt-4 grid gap-3 md:grid-cols-2">
                    <label
                        class="flex cursor-pointer items-start gap-3 rounded-xl border p-4 transition"
                        :class="startMode === 'sample' ? 'border-teal-500 bg-teal-50/60' : 'border-slate-200 bg-white hover:bg-slate-50'"
                    >
                        <input v-model="startMode" type="radio" value="sample" class="mt-1 accent-teal-600" />
                        <span class="flex-1">
                            <span class="block text-sm font-semibold text-slate-800">تجربة أول عدد من الصفوف</span>
                            <span class="mt-1 block text-xs text-slate-500">
                                يعالج أول {{ selectedHeaderCount || '—' }} صف من الشيت (بعد صف العناوين).
                            </span>
                            <span v-if="startMode === 'sample'" class="mt-2 flex items-center gap-2">
                                <input
                                    v-model="sampleLimit"
                                    type="number"
                                    min="1"
                                    :max="batch.total_rows"
                                    class="w-28 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm"
                                />
                                <span class="text-xs text-slate-500">من إجمالي {{ batch.total_rows }}</span>
                            </span>
                        </span>
                    </label>

                    <label
                        class="flex cursor-pointer items-start gap-3 rounded-xl border p-4 transition"
                        :class="startMode === 'all' ? 'border-teal-500 bg-teal-50/60' : 'border-slate-200 bg-white hover:bg-slate-50'"
                    >
                        <input v-model="startMode" type="radio" value="all" class="mt-1 accent-teal-600" />
                        <span class="flex-1">
                            <span class="block text-sm font-semibold text-slate-800">كل الصفوف</span>
                            <span class="mt-1 block text-xs text-slate-500">
                                يعالج كل {{ batch.total_rows }} صف. استخدمه بعد ما تطمن على نتيجة التجربة.
                            </span>
                        </span>
                    </label>
                </div>

                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <button
                        type="button"
                        class="rounded-xl bg-teal-600 px-6 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-700 disabled:cursor-not-allowed disabled:opacity-60"
                        :disabled="starting || uploading || savingMapping || batch.status !== 'uploaded'"
                        @click="startProcessing"
                    >
                        {{ starting ? 'جاري البدء...' : `ابدأ المعالجة (${selectedHeaderCount} صف)` }}
                    </button>

                    <button
                        v-if="batch.status === 'paused'"
                        type="button"
                        class="rounded-xl bg-amber-500 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-amber-600"
                        @click="resumeUpload"
                    >
                        استكمال الدفعة
                    </button>

                    <button
                        v-if="['queued', 'running', 'paused', 'completed'].includes(batch.status)"
                        type="button"
                        class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-50"
                        @click="openBatch(batch.id)"
                    >
                        فتح شاشة متابعة التقدم
                    </button>
                </div>

                <p v-if="batch.status !== 'uploaded'" class="mt-3 text-xs text-slate-500">
                    الدفعة دي حالتها الحالية: <span class="font-semibold">{{ statusLabel(batch.status) }}</span>
                    — تابع التقدم أو أوقف/استكمل من شاشة المتابعة.
                </p>
            </section>
        </template>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-base font-bold text-slate-800">آخر الدفعات</h2>
                <RouterLink to="/progress" class="text-sm font-semibold text-teal-700 hover:text-teal-800">
                    متابعة التقدم ←
                </RouterLink>
            </div>

            <p v-if="!batches.length && !batchesLoading" class="mt-3 text-sm text-slate-500">مفيش دفعات مرفوعة لسه.</p>

            <div v-else class="mt-3 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-xs text-slate-500">
                        <tr>
                            <th class="px-3 py-2 text-right font-semibold">#</th>
                            <th class="px-3 py-2 text-right font-semibold">الملف</th>
                            <th class="px-3 py-2 text-right font-semibold">الصفوف</th>
                            <th class="px-3 py-2 text-right font-semibold">الحالة</th>
                            <th class="px-3 py-2 text-right font-semibold">تاريخ الرفع</th>
                            <th class="px-3 py-2 text-right font-semibold"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in batches" :key="item.id" class="border-t border-slate-100">
                            <td class="px-3 py-2 text-slate-500">{{ item.id }}</td>
                            <td class="max-w-xs truncate px-3 py-2 font-medium text-slate-700" :title="item.original_filename">
                                {{ item.original_filename }}
                            </td>
                            <td class="px-3 py-2 text-slate-600">
                                {{ item.selected_rows || 0 }} / {{ item.total_rows }}
                            </td>
                            <td class="px-3 py-2">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold" :class="statusClass(item.status)">
                                    {{ statusLabel(item.status) }}
                                </span>
                            </td>
                            <td class="whitespace-nowrap px-3 py-2 text-xs text-slate-500">{{ formatDate(item.created_at) }}</td>
                            <td class="px-3 py-2 text-left">
                                <button
                                    type="button"
                                    class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                                    @click="openBatch(item.id)"
                                >
                                    فتح
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
