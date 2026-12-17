<script setup>
import { onMounted, reactive, ref } from 'vue';
import { api } from '../api';

const loading = ref(true);
const saving = ref(false);
const successMessage = ref('');
const errorMessage = ref('');
const errors = ref({});

const settings = reactive({
    vision_match_threshold: 0.85,
    images_min_per_product: 3,
    images_max_per_product: 5,
    image_max_candidates: 10,
    image_min_long_side: 800,
    image_output_size: 1200,
    image_padding_percent: 8,
    image_jpg_quality: 92,
    image_disk: 'public',
    image_public_base_url: '',
    gemini_model: 'gemini-3.8-flash',
});

const keys = reactive({
    serper_api_key: { configured: false, hint: null },
    gemini_api_key: { configured: false, hint: null },
});

const secrets = reactive({
    serper_api_key: '',
    gemini_api_key: '',
});

const clearSecrets = reactive({
    serper_api_key: false,
    gemini_api_key: false,
});

function applyPayload(payload) {
    Object.assign(settings, payload.settings || {});
    Object.assign(keys, payload.keys || {});
}

async function load() {
    loading.value = true;
    errorMessage.value = '';
    try {
        applyPayload(await api('/api/settings'));
    } catch (error) {
        errorMessage.value = error.message;
    } finally {
        loading.value = false;
    }
}

async function save() {
    saving.value = true;
    successMessage.value = '';
    errorMessage.value = '';
    errors.value = {};

    const body = {
        vision_match_threshold: Number(settings.vision_match_threshold),
        images_min_per_product: Number(settings.images_min_per_product),
        images_max_per_product: Number(settings.images_max_per_product),
        image_max_candidates: Number(settings.image_max_candidates),
        image_min_long_side: Number(settings.image_min_long_side),
        image_output_size: Number(settings.image_output_size),
        image_padding_percent: Number(settings.image_padding_percent),
        image_jpg_quality: Number(settings.image_jpg_quality),
        image_disk: settings.image_disk,
        image_public_base_url: settings.image_public_base_url || null,
        gemini_model: settings.gemini_model,
    };

    for (const field of ['serper_api_key', 'gemini_api_key']) {
        if (clearSecrets[field]) {
            body['clear_' + field] = true;
        } else if (secrets[field].trim() !== '') {
            body[field] = secrets[field].trim();
        }
    }

    try {
        const payload = await api('/api/settings', { method: 'PUT', body });
        applyPayload(payload);
        for (const field of ['serper_api_key', 'gemini_api_key']) {
            secrets[field] = '';
            clearSecrets[field] = false;
        }
        successMessage.value = payload.message || 'تم الحفظ.';
    } catch (error) {
        errorMessage.value = error.message;
        errors.value = error.errors || {};
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>

<template>
    <div class="space-y-6">
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-bold text-slate-900">الإعدادات</h1>
                <p class="mt-1 text-sm text-slate-500">المفاتيح بتتخزن في ملف <code class="rounded bg-slate-200 px-1 text-xs">.env</code> فقط، وباقي القيم في قاعدة البيانات.</p>
            </div>
            <button
                type="button"
                class="rounded-xl bg-teal-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-700 disabled:cursor-not-allowed disabled:opacity-60"
                :disabled="loading || saving"
                @click="save"
            >
                {{ saving ? 'جاري الحفظ...' : 'حفظ الإعدادات' }}
            </button>
        </header>

        <div v-if="successMessage" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {{ successMessage }}
        </div>
        <div v-if="errorMessage" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
            {{ errorMessage }}
            <ul v-if="Object.keys(errors).length" class="mt-2 list-disc space-y-1 pr-5 text-xs">
                <li v-for="(messages, field) in errors" :key="field">{{ messages[0] }}</li>
            </ul>
        </div>

        <div v-if="loading" class="text-sm text-slate-500">جاري تحميل الإعدادات...</div>

        <form v-else class="space-y-6" @submit.prevent="save">
            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold text-slate-900">مفاتيح الـ API</h2>
                <p class="mt-1 text-sm text-slate-500">اترك الحقل فاضي عشان تحتفظ بالمفتاح المحفوظ. القيمة الكاملة مش بتظهر تاني.</p>

                <div class="mt-5 grid gap-5 md:grid-cols-2">
                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <label class="text-sm font-semibold text-slate-700" for="serper_api_key">Serper API Key</label>
                            <span
                                :class="[
                                    'rounded-full px-2.5 py-0.5 text-[11px] font-semibold',
                                    keys.serper_api_key.configured ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500',
                                ]"
                            >
                                {{ keys.serper_api_key.configured ? 'محفوظ ' + keys.serper_api_key.hint : 'غير مضاف' }}
                            </span>
                        </div>
                        <input
                            id="serper_api_key"
                            v-model="secrets.serper_api_key"
                            type="password"
                            autocomplete="new-password"
                            class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                            :placeholder="keys.serper_api_key.configured ? 'اكتب مفتاح جديد للتغيير' : 'اكتب المفتاح'"
                        />
                        <label class="mt-2 flex items-center gap-2 text-xs text-slate-500">
                            <input v-model="clearSecrets.serper_api_key" type="checkbox" class="rounded border-slate-300" :disabled="!keys.serper_api_key.configured" />
                            حذف المفتاح المحفوظ
                        </label>
                    </div>

                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <label class="text-sm font-semibold text-slate-700" for="gemini_api_key">Gemini API Key</label>
                            <span
                                :class="[
                                    'rounded-full px-2.5 py-0.5 text-[11px] font-semibold',
                                    keys.gemini_api_key.configured ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500',
                                ]"
                            >
                                {{ keys.gemini_api_key.configured ? 'محفوظ ' + keys.gemini_api_key.hint : 'غير مضاف' }}
                            </span>
                        </div>
                        <input
                            id="gemini_api_key"
                            v-model="secrets.gemini_api_key"
                            type="password"
                            autocomplete="new-password"
                            class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                            :placeholder="keys.gemini_api_key.configured ? 'اكتب مفتاح جديد للتغيير' : 'اكتب المفتاح'"
                        />
                        <label class="mt-2 flex items-center gap-2 text-xs text-slate-500">
                            <input v-model="clearSecrets.gemini_api_key" type="checkbox" class="rounded border-slate-300" :disabled="!keys.gemini_api_key.configured" />
                            حذف المفتاح المحفوظ
                        </label>
                    </div>

                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="gemini_model">موديل Gemini</label>
                        <input
                            id="gemini_model"
                            v-model="settings.gemini_model"
                            type="text"
                            class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                        />
                        <p class="mt-1 text-xs text-slate-500">هيتم التحقق من اسم الموديل الحالي قبل ربط الـ AI.</p>
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold text-slate-900">التحقق والمطابقة</h2>
                <div class="mt-5 grid gap-5 md:grid-cols-2">
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="vision_match_threshold">حد الثقة للمطابقة (Vision threshold)</label>
                        <input
                            id="vision_match_threshold"
                            v-model.number="settings.vision_match_threshold"
                            type="number"
                            step="0.01"
                            min="0"
                            max="1"
                            class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none transition focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                        />
                        <p class="mt-1 text-xs text-slate-500">أقل من القيمة دي = يحتاج مراجعة بشرية (الافتراضي 0.85).</p>
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold text-slate-900">الصور</h2>
                <div class="mt-5 grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="images_min_per_product">أقل عدد صور للمنتج</label>
                        <input id="images_min_per_product" v-model.number="settings.images_min_per_product" type="number" min="1" max="10" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-500 focus:ring-2 focus:ring-teal-100" />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="images_max_per_product">أقصى عدد صور للمنتج</label>
                        <input id="images_max_per_product" v-model.number="settings.images_max_per_product" type="number" min="1" max="10" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-500 focus:ring-2 focus:ring-teal-100" />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="image_max_candidates">أقصى عدد صور مرشحة للتحميل</label>
                        <input id="image_max_candidates" v-model.number="settings.image_max_candidates" type="number" min="1" max="30" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-500 focus:ring-2 focus:ring-teal-100" />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="image_min_long_side">أقل طول للضلع (بكسل)</label>
                        <input id="image_min_long_side" v-model.number="settings.image_min_long_side" type="number" min="100" max="5000" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-500 focus:ring-2 focus:ring-teal-100" />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="image_output_size">حجم الصورة النهائية (مربع)</label>
                        <input id="image_output_size" v-model.number="settings.image_output_size" type="number" min="200" max="5000" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-500 focus:ring-2 focus:ring-teal-100" />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="image_padding_percent">نسبة الهامش حول المنتج %</label>
                        <input id="image_padding_percent" v-model.number="settings.image_padding_percent" type="number" min="0" max="30" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-500 focus:ring-2 focus:ring-teal-100" />
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="image_jpg_quality">جودة JPG</label>
                        <input id="image_jpg_quality" v-model.number="settings.image_jpg_quality" type="number" min="1" max="100" class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-500 focus:ring-2 focus:ring-teal-100" />
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
                <h2 class="font-semibold text-slate-900">تخزين الصور والرابط العام</h2>
                <div class="mt-5 grid gap-5 md:grid-cols-2">
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="image_disk">مكان التخزين</label>
                        <select id="image_disk" v-model="settings.image_disk" class="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm outline-none focus:border-teal-500 focus:ring-2 focus:ring-teal-100">
                            <option value="public">القرص المحلي العام (public)</option>
                            <option value="s3">S3</option>
                        </select>
                    </div>
                    <div>
                        <label class="text-sm font-semibold text-slate-700" for="image_public_base_url">الرابط العام للصور (Public image base URL)</label>
                        <input
                            id="image_public_base_url"
                            v-model="settings.image_public_base_url"
                            type="url"
                            dir="ltr"
                            placeholder="https://cdn.example.com/snapcode"
                            class="mt-2 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm outline-none focus:border-teal-500 focus:ring-2 focus:ring-teal-100"
                        />
                        <p class="mt-1 text-xs text-slate-500">لو فاضي، الـ MainImageLink الأصلي هيفضل زي ما هو عند التصدير.</p>
                    </div>
                </div>
            </section>
        </form>
    </div>
</template>
