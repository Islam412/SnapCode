<script setup>
import { RouterLink, RouterView } from 'vue-router';

const navItems = [
    { to: '/', label: 'بحث منتج واحد', hint: 'باركود أو اسم', icon: '🔎' },
    { to: '/upload', label: 'رفع Excel', hint: 'معالجة دفعات', icon: '📄' },
    { to: '/progress', label: 'متابعة التقدم', hint: 'الحالة والتكلفة', icon: '📊' },
    { to: '/review', label: 'المراجعة', hint: 'اعتماد النتائج', icon: '🖼️' },
    { to: '/settings', label: 'الإعدادات', hint: 'المفاتيح والخيارات', icon: '⚙️' },
];
</script>

<template>
    <div class="min-h-screen bg-slate-50 text-slate-800 md:flex">
        <aside class="bg-slate-900 text-slate-100 md:flex md:w-64 md:flex-col md:shrink-0">
            <div class="flex items-center gap-3 border-b border-white/10 px-5 py-5">
                <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-teal-500 text-lg font-bold text-white shadow-lg shadow-teal-500/30">
                    S
                </div>
                <div>
                    <div class="text-lg font-bold tracking-tight">SnapCode</div>
                    <div class="text-xs text-slate-400">بيانات وصور المنتجات</div>
                </div>
            </div>

            <nav class="flex gap-2 overflow-x-auto p-3 md:flex-1 md:flex-col md:overflow-visible">
                <RouterLink
                    v-for="item in navItems"
                    :key="item.to"
                    :to="item.to"
                    class="flex min-w-max items-center gap-3 rounded-xl px-3 py-2.5 text-sm text-slate-300 transition hover:bg-white/5 hover:text-white"
                    active-class="bg-teal-500/15 text-white ring-1 ring-inset ring-teal-400/30"
                >
                    <span class="text-base">{{ item.icon }}</span>
                    <span class="flex flex-col">
                        <span class="font-semibold">{{ item.label }}</span>
                        <span class="text-[11px] text-slate-400">{{ item.hint }}</span>
                    </span>
                </RouterLink>
            </nav>

            <div class="hidden border-t border-white/10 px-5 py-4 text-[11px] leading-relaxed text-slate-400 md:block">
                الواجهة بالعربية — اتجاه من اليمين لليسار
            </div>
        </aside>

        <main class="min-w-0 flex-1">
            <div class="mx-auto max-w-6xl px-4 py-6 md:px-8 md:py-8">
                <RouterView />
            </div>
        </main>
    </div>
</template>
