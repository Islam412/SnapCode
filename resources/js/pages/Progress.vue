<template>
    <div class="space-y-6">
        <header>
            <h1 class="text-2xl font-bold text-slate-900">متابعة التقدم</h1>
            <p class="mt-1 text-sm text-slate-500">إجمالي الصفوف، تم، يحتاج مراجعة، فشل، وعدد استدعاءات الـ API المستخدمة.</p>
        </header>

        <section class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div v-for="card in ['الإجمالي', 'تم', 'يحتاج مراجعة', 'فشل']" :key="card" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <div class="text-sm text-slate-500">{{ card }}</div>
                <div class="mt-2 text-2xl font-bold text-slate-300">—</div>
            </div>
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-6 text-sm text-slate-500 shadow-sm">
            شاشة المتابعة الحية هتتضاف مع المرحلة 6 (بعد Jobs وExcel).
        </section>
    </div>
</template>
