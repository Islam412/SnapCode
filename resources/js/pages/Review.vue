<template>
    <div class="space-y-6">
        <header>
            <h1 class="text-2xl font-bold text-slate-900">المراجعة</h1>
            <p class="mt-1 text-sm text-slate-500">مقارنة القديم بالجديد، معرض الصور، اختيار الصورة الرئيسية وترتيبها، تعديل النصوص، والموافقة.</p>
        </header>

        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <div class="grid gap-4 md:grid-cols-2">
                <div class="rounded-xl bg-slate-50 p-4">
                    <div class="text-xs font-semibold text-slate-400">البيانات الحالية</div>
                    <div class="mt-3 h-20 rounded-lg border border-dashed border-slate-300"></div>
                </div>
                <div class="rounded-xl bg-teal-50/60 p-4">
                    <div class="text-xs font-semibold text-teal-600">البيانات الجديدة</div>
                    <div class="mt-3 h-20 rounded-lg border border-dashed border-teal-300"></div>
                </div>
            </div>
            <p class="mt-4 text-sm text-slate-500">شاشة المراجعة هتتكامل بعد تنفيذ مراحل الصور والنصوص (3 و4 و5).</p>
        </section>
    </div>
</template>
