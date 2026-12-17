# حالة المشروع

## الوضع الحالي
المراحل 1 (الأساس) و2 (البحث عن منتج واحد) و3 (معالجة الصور) و4 (Vision + النصوص) و5 (شاشة المراجعة) خلصوا. شاشة المراجعة بتعرض المنتجات بفلاتر (حالة/بحث/ترقيم) مع القديم vs الجديد جنب بعض، تعديل النصوص (6 حقول + رابط صورة مرجعية)، معرض صور مع اختيار الرئيسية/ترتيب/حذف/رفع يدوي، أزرار Vision وتوليد النصوص، واعتماد/إلغاء اعتماد مع تحذيرات. 75 اختبار ناجح / 773 assertion + build + smoke test HTTP. في انتظار موافقة المستخدم على المرحلة 5 قبل المرحلة 6 (رفع Excel الجماعي + Jobs + إيقاف/استكمال + تقدم).

## اللي تم
- [x] 1. إعداد المشروع وقاعدة البيانات (متجرب: اختبارات + build للواجهة)
  - Laravel 13.11.0 + PHP 8.3.37 + MySQL 8.4.3 (قاعدة `snapcode`) + Node 26.15 + Vue 3 / Vite 8 / Tailwind 4.
  - تفعيل `extension=zip` في `C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.ini`.
  - تثبيت `maatwebsite/excel` 4.0.7.
  - ملف العينة في `storage/samples/DRAFTTTTTT_omar_22.xlsx` (Sheet1: 717 منتج، 39 عمود، مفيش باركود).
  - جداول: `settings`, `import_batches`, `products`, `product_images`, `product_sources`, `search_cache`, `api_usages` + جداول Laravel.
  - Models + `config/snapcode.php` + `.env.example` (المفاتيح فاضية، مفيش أسرار في الكود).
  - `SettingsService` + `EnvFileWriter` + `GET/PUT /api/settings` + شاشة إعدادات عربية RTL.
- [x] 2. البحث عن منتج واحد (متجرب: 37 اختبار / 246 assertion + live lookup على Open Beauty Facts للباركود 3560070791460)
  - `app/Services/Search/BarcodeValidator.php`: التحقق من EAN-8 / UPC-A / EAN-13 / GTIN-14 (check digit + canonical GTIN-14).
  - `app/Services/Search/BarcodeLookupService.php`: بحث بالباركود في Open Beauty Facts ثم Open Food Facts ثم Open Products Facts (`/api/v3/product/{barcode}.json`) وقبول التطابق الحرفي فقط؛ المطابقة الغلط تُرفض (`mismatch`) و404 = `not_found`.
  - واجهة `Search\Contracts\WebSearchProvider` + تنفيذ `SerperProvider` (`POST /search` و `POST /images` بهيدر `X-API-KEY`) — قابل لإضافة مزودين تانيين.
  - `SearchQueryBuilder`: بناء استعلامات من brand/name_en/name_ar/size/shade بدون تكرار الماركة/الحجم، وبيشيل الأكواد الملحقة بالأسماء (مثل `223`، `616`، `% 15`، `%20`، `20%عرض`، `%15خصم`) وبيحتفظ بأرقام الدرجات المكتوبة بعد Shade/رقم.
  - `ProviderCaller` + `ProviderRateLimiter` + `ExternalHttpClient` + `ExternalApiException`: كاش في `search_cache` (reruns بتكلفة صفر)، rate limiting محلي (Open Facts 15/دقيقة، Serper 60/دقيقة)، retries مع backoff أُسّي، timeouts، تسجيل في `api_usages` مع تكلفة تقديرية.
  - `ProductSearchService`: يخزن المنتج والمصادر وصور المرشحين، ويفرق بين `is_api_error` (=true مع `error_message`) و"مفيش نتائج" (`not_found` و`is_api_error=false`). صور Open Facts بتتحول تلقائيًا من `.400.jpg` لـ `.full.jpg` عشان متترفضش في مرحلة الصور.
  - `POST /api/search` (throttle 30/دقيقة) مع idempotency اختياري بهيدر `Idempotency-Key`.
  - شاشة `resources/js/pages/SingleSearch.vue`: فورم عربي/إنجليزي، عرض النتيجة والتصنيف/الأخطاء/الاستعلامات/النتائج/الصور المرشحة والتكلفة.
  - اختبارات: `tests/Feature/SearchTest.php`، `tests/Feature/ExternalHttpClientTest.php`، `tests/Unit/BarcodeValidatorTest.php`، `tests/Unit/SearchQueryBuilderTest.php`، `tests/Unit/ProviderRateLimiterTest.php`.
- [x] 3. الصور (متجرب: 56 اختبار / 467 assertion + build + تجربتين حقيقيتين بـ rembg على الباركود 3560070791460)
  - `app/Services/Http/HostResolver.php` + `SystemHostResolver.php` + `UrlSafetyValidator.php`: منع عناوين الشبكة الداخلية/الخاصة/المحجوزة (IPv4 + IPv6 + IPv4-mapped) وأسماء مثل localhost/.local/.internal، والتحقق بيتعاد مع كل redirect، مع تثبيت الـ IP الصالح في curl. `tests/Support/FakeHostResolver.php` للاختبارات.
  - `app/Services/Images/SafeImageDownloader.php`: تنزيل بـ timeout/retries/backoff، حد أقصى للحجم (`IMAGE_MAX_BYTES` افتراضي 15MB)، حد أقصى للـ redirects (`IMAGE_MAX_REDIRECTS=3`) مع رفض أي redirect لعنوان داخلي، رفض content-type غير الصور، logging.
  - `app/Services/Images/PerceptualHash.php`: DCT pHash 64-bit (16 hex) + Hamming distance؛ `IMAGE_PHASH_MAX_DISTANCE=8`.
  - إزالة الخلفية: واجهة `Images\Contracts\BackgroundRemover` + تنفيذ `RembgBackgroundRemover` (Symfony Process → `scripts/rembg_remove.py` في `storage/rembg-venv` Python 3.13، `REMBG_PYTHON` في `.env`، timeout `REMBG_TIMEOUT=300`). التطبيق بيجرب `birefnet-general` ثم `isnet-general-use` (`REMBG_MODELS`) ولو فشل الاتنين الصورة تتحط `failed` بسبب `rembg_failed`.
  - `WhiteBackgroundComposer`: بيقصّ الحواف الشفافة (alpha bbox) عشان المنتج ياخد الهامش 8% بدقة، بيوسّط المنتج، بيمنع التكبير (no upscale)، قماش مربع = min(1200، أكبر ضلع للمصدر)، خلفية `#FFFFFF`، JPG بجودة 92.
  - `CutoutAnalyzer`: بيكشف `cutout_empty` (شفافية شبه كاملة)، `cutout_bg_not_removed` (عتامة شبه كاملة)، `possible_white_product` (منتج أبيض/فاتح على أبيض)؛ الصورة تتعلّم `needs_review=true` + `review_note` والمنتج يتعلّم سبب في `needs_review_reason`.
  - `ProductImageService`: بيعالج لحد `IMAGE_MAX_CANDIDATES=10` مرشح؛ بيرفض `too_small` (< 800px افتراضيًا) و`duplicate_phash` و`over_limit`؛ بيفصل `failed` عن `rejected`؛ بيحفظ الأصل في `products/{id}/original/{image_id}.{ext}` والنهائية في `products/{id}/processed/{image_id}.jpg`؛ بيختار أفضل 3-5 صور (غير المعلّمة أولًا ثم الأكبر) ويظبط `position` + `is_main`؛ idempotent (إعادة التشغيل مش بتعيد تنزيل الصور المعالجة).
  - `GET /api/products/{product}/images` + `POST /api/products/{product}/images/process` (throttle 10/دقيقة) + `ProductImageController`.
  - `SingleSearch.vue`: زر "معالجة الصور الآن" + ملخص (مرشحات/معالجة/محتفظ بها/محتاجة مراجعة/مرفوضة/فشلت) + معرض الصور البيضاء مع علامة المراجعة + قائمة المرفوض/الفاشل مع السبب.
  - اختبارات: `tests/Feature/ImageProcessingTest.php` (10 اختبارات)، `tests/Unit/UrlSafetyValidatorTest.php`، `tests/Unit/PerceptualHashTest.php`، `tests/Unit/ImageToolsTest.php` + `tests/Support/{FakeBackgroundRemover,ImageFixtures,FakeHostResolver}.php`.
  - تجربة حقيقية: المنتج product#2 بـ `isnet-general-use` (~5.4 ثانية للصورة 1073×2606) والمنتج product#3 بأولوية `birefnet-general` (~47.7 ثانية) → الاتنين أنتجوا `products/{id}/processed/*.jpg` مقاس 1200×1200 JPG بزوايا `#FFFFFF`، والحالات والملفات في `storage/app/public/products/`.
  - مراجعة كود بعد المرحلة 3 (58 اختبار / 489 assertion + build):
    - إصلاح تشغيل rembg تحت `artisan serve` على Windows: `ServeCommand` بيشيل متغيرات البيئة غير المسموحة و`$_ENV` فاضي (`variables_order=GPCS`)، فـ Python كان بيفشل بـ `WinError 10106`. `RembgBackgroundRemover::buildEnvironment()` بيعيد بناء `SystemRoot`/`PATH`/`TEMP`... قبل تشغيل Python — اتأكدنا بتشغيل حقيقي (product#4: 42.7 ثانية مع birefnet-general).
    - إعادة التشغيل بقت بتعيد محاولة الصور اللي حالتها `failed` (مش بتفضل عالقة) + اختبار جديد.
    - `presentImages` بيحترم `image_public_base_url` من الإعدادات في روابط الأصل/المعالجة.
    - إمكانية تفريغ الإعدادات النصية الاختيارية (زي `image_public_base_url`) بإرسال `null` + اختبار جديد.
    - `is_main` بيتظبط صح لأول صورة مرشحة (كان بيقارن بعد increment).
    - `UrlSafetyValidator` بقى بيتعامل صح مع IPv4-mapped IPv6 بالصيغة السداسية (`::ffff:5db8:d822`) وبيرفض 6to4/Teredo/NAT64، مع اختبارات للحالات دي.
    - تثبيت IPv6 في `CURLOPT_RESOLVE` بين قوسين، وتنظيف كود البحث من شرط زائد.
    - الواجهة بتحدّث حالة المنتج بعد معالجة الصور مباشرة.
- [x] 4. الاسم والوصف عربي وإنجليزي (متجرب: mocks لـ Gemini — 67 اختبار / 601 assertion + build؛ الاتصال الحقيقي محتاج مفتاح Gemini)
  - `app/Services/Ai/GeminiClient.php`: استدعاء `POST {base_url}/models/{model}:generateContent` بهيدر `x-goog-api-key`، `responseMimeType=application/json` + `responseSchema`، timeout من `GEMINI_TIMEOUT`، retries/backoff عبر `ExternalHttpClient`، rate limiting `gemini` (15/دقيقة افتراضيًا)، تسجيل استخدام وتكلفة تقديرية في `api_usages` وتخزين الناتج في `search_cache` (reruns بتكلفة صفر). الموديل الافتراضي `gemini-3.8-flash` (قابل للتغيير من `GEMINI_MODEL` أو شاشة الإعدادات).
  - `app/Services/Ai/ProductVisionVerifier.php`: `POST /api/products/{product}/verify-images` (throttle 10/دقيقة) — يأخذ صور المنتج الجاهزة (`processed`، حتى `VISION_MAX_IMAGES=5`) + الصورة المرجعية (`reference_image_url` اختياريًا من الـ request أو المنتج) بتحميل آمن عبر `SafeImageDownloader` (حماية SSRF)، يرسلهم في طلب Gemini واحد مع schema يرجع لكل صورة `{index, is_match, confidence, reason}`. بيحفظ `match_confidence`/`match_reason` على `product_images` و`confidence`/`match_reason` على المنتج، وأي صورة `is_match=false` أو `confidence < VISION_MATCH_THRESHOLD` (0.85) تتعلم `needs_review` والمنتج يتعلم سبب `Vision check` في `needs_review_reason`. لو الثقة أقل من الحد أو مفيش صورة مطابقة → الحالة تفضل `needs_review` والبيانات القديمة محفوظة.
  - `app/Services/Ai/ProductTextGenerator.php`: `POST /api/products/{product}/generate-text` (throttle 10/دقيقة) — بيولّد `name_en`/`name_ar` (Brand + Line + Product type + Variant + Size بشكل طبيعي) و`description_en/ar` و`short_description_en/ar` من حقول المنتج + `original_data` + `product_sources` فقط، مع منع اختراع مكونات/ادعاءات طبية وطلب إرجاع نص فاضي لو المعلومة مش موجودة. بيرجع `source_urls` وبيتصفّى لأي URLs من المصادر المحفوظة فقط، وبيتخزن في `products.text_sources` + `text_generated_at` (migration `2026_12_17_000008`). لو الناتج فاضي بالكامل → 422 ومفيش أي كتابة على المنتج؛ الحقول الناقصة متكتبش فوق القديم والاسم الناقص يتسجل في `needs_review_reason`. الكاش مبني على الحقول الثابتة + المصادر عشان إعادة التشغيل متكلفش حاجة.
  - `app/Http/Controllers/Api/ProductAiController.php`: endpoints الاتنين مع أخطاء عربية واضحة (مفتاح ناقص/مرفوض 422، rate limit 429، timeout/شبكة/رد غير صالح 502) وتسجيل الأخطاء.
  - `config/snapcode.php` + `.env.example` + `.env`: إعدادات `gemini` (`base_url`/`model`/`timeout`/`max_output_tokens=3000`/`temperature`/`max_reference_bytes`/`cost_per_call_usd`)، `rate_limits.gemini_per_minute=15`، `vision.max_images=5`، `text.max_sources=12`، `text.max_source_chars=600`.
  - `ProductSearchService`/`SearchController`: إرجاع `reference_image_url` ضمن بيانات المنتج. `ProductImageService::presentImages` بقى بيرجع `match_confidence`/`match_reason`.
  - `SingleSearch.vue`: قسم "الذكاء الاصطناعي (Vision + توليد النصوص)" فيه حقل رابط الصورة المرجعية (اختياري)، زر التحقق من الصور وزر توليد النصوص، وعرض ملخص/نتائج Vision لكل صورة (مطابقة/غير مطابقة/تحتاج مراجعة + confidence + reason) وعرض النصوص المولدة والمصادر المستخدمة، وتحديث حالة المنتج مباشرة.
  - اختبارات: `tests/Feature/ProductAiTest.php` (9 اختبارات mocks: مطابقة بمرجع + كاش، ثقة منخفضة/عدم تطابق + رفض رابط مرجعي داخلي 127.0.0.1، صور مش جاهزة/رابط غير صالح، مفتاح ناقص، رد JSON غير صالح، توليد نصوص + حفظ المصادر ورفض URL مخترع، ناتج فاضي بدون overwrite، حقول ناقصة، مفيش بيانات كافية).

- [x] 5. شاشة المراجعة (متجرب: 8 اختبارات جديدة في `ProductReviewTest` → الإجمالي 75 اختبار / 773 assertion + build + smoke test HTTP)
  - `app/Services/Review/ProductReviewService.php` + `app/Http/Controllers/Api/ProductReviewController.php`:
    - `GET /api/products?status=&q=&page=&per_page=` قائمة مراجعة بترقيم (per_page حتى 100)، بحث بالاسم العربي/الإنجليزي/SKU/الباركود/productid، ترتيب `needs_review` أولًا ثم `approved` آخرًا، وcounts لكل حالة (بتحترم البحث وبتتجاهل الفلتر المختار).
    - `GET /api/products/{product}` تفاصيل: المنتج بالحقول الجديدة + `original_data` القديمة + الصور + المصادر (`snippet` مختصر ≤400 حرف) + `review` (`can_approve`, `warnings`, `processed_images`, `flagged_images`, `is_approved`).
    - `PUT /api/products/{product}` تعديل 6 حقول نصية (`name_en/ar`, `description_en/ar`, `short_description_en/ar`) + `reference_image_url` (اختياري http/https)؛ القيمة الفاضية تتفضّى (`null`)؛ الحقول الأصلية/`original_data` متتغيرش؛ validation عربي.
    - `POST /api/products/{product}/approve`: يشترط الاسمين عربي وإنجليزي (422 لو ناقص)؛ يضمن صورة رئيسية لو فيه صور جاهزة؛ يرجع `warnings` لو مفيش صور أو فيه صور معلّمة/غير مُتحقق منها؛ `POST .../unapprove` يرجّع الحالة `needs_review`.
  - إدارة الصور في `ProductImageService`: `mainImageUrl` + `publicUrl` + `setMain` + `reorder` + `deleteImage` + `addManualImage` + `is_manual` في `presentImages`:
    - `DELETE /api/products/{product}/images/{image}` يحذف الصف والملفات (أصل/معالجة) ويعيد ترتيب الباقي ويضمن صورة رئيسية.
    - `POST .../images/reorder` بـ `image_ids` (لازم كل الصور الجاهزة بدون تكرار، أول صورة = الرئيسية).
    - `POST .../images/{image}/main` تعيين مباشر مع نقلها للمقدمة.
    - `POST .../images/upload` (multipart، حتى 15MB، JPG/PNG/WEBP/GIF): يرفض التالف/الصغير (< 800px لأطول ضلع)/المكرر (phash) برسائل عربية قبل إنشاء الصف؛ يعالج rembg (ولو فشل كل الموديلات يحفظ الأصل على خلفية بيضاء معلّم `rembg_failed_used_original` بدل الضياع)؛ الصورة الجديدة تبقى رئيسية والمنتج `needs_review`؛ throttle 20/دقيقة.
  - `resources/js/pages/Review.vue`: شاشة مراجعة RTL كاملة — قائمة جانبية بفلاتر الحالة + بحث + pagination + counts، عرض old vs new جنب بعض، فورم تعديل مع أخطاء لكل حقل، أزرار الحفظ/الاعتماد/إلغاء الاعتماد/أدوات AI (Vision + توليد النصوص)، معرض الصور (رئيسية/ترتيب/حذف/رفع يدوي/روابط أصل ومصدر/ملاحظات المراجعة)، قسم الصور المرفوضة، وقسم المصادر مع تعليم المصادر المستخدمة في آخر توليد؛ دعم `?product={id}` (auto-open) وربط من `SingleSearch.vue` بزر "فتح في شاشة المراجعة".
  - تعديل بسيط: `resources/js/api.js` يدعم `FormData` (مش بيحط Content-Type JSON)؛ `SettingsTest` بقى معزول عن مفاتيح `.env` المحلية؛ إصلاح `applyOrder` (كان بيسيب `is_main=false` في قاعدة البيانات لو القيمة في الموديل مش متغيرة).
  - اختبارات `tests/Feature/ProductReviewTest.php` (8 اختبارات): list/filters/counts/search/pagination/validation؛ detail (old vs new/images/sources/review/warnings)؛ update + validation؛ approve (422 للاسم الناقص، ضمان main، تحذير مفيش صور) + unapprove؛ setMain/reorder (ملكية الصور والتحقق من التكرار/النقص)؛ delete (حذف الملفات + إعادة التعيين)؛ manual upload (نجاح + فشل rembg fallback) + رفض التالف/الصغير/المكرر/الملف الناقص.

## اللي ناقص
- [ ] 6. رفع Excel والمعالجة (Jobs، إيقاف/استكمال، تقدم).
- [ ] 7. التصدير و ZIP.
- [ ] 8. تجربة 20 منتج ثم كل الـ 717.

## متجربش لسه
- الاتصال الحقيقي بـ Gemini: مفتاح `GEMINI_API_KEY` فاضي في `.env` (أضفه من شاشة الإعدادات أو `.env`) — اختبارات المرحلة 4 كلها mocks. أول تجربة حقيقية تتأكد من `gemini-3.8-flash` وحدود الحساب (RPM/RPD) و`responseSchema` (لو الموديل اختلف أو schema اترفض من الموديل غيّر `GEMINI_MODEL` من الإعدادات).
- Serper: اتضاف المفتاح في `.env` بس (مش في أي ملف تاني) واتجرب بحث حقيقي: باركود `8006540833933` + Bionnex Perfederm Cracked Heel Cream 50 ml → product#8 بحالة `needs_review`، 19 نتيجة ويب + 10 صور مرشحة، 3 استدعاءات Serper (~$0.004)، والـ 404 بتاعة Open Facts جت من الكاش. الباركود نفسه مش موجود في الـ 3 قواعد، فالنتائج المفيدة جت من استعلام الاسم.
- اختبار المرحلة 3 بصور متعددة حقيقية من Serper (محتاج مفتاح Serper؛ الاختبارات بـ mocks وتم اختبار صورة حقيقية واحدة من Open Beauty Facts).
- Queue worker (`php artisan queue:work`) لسه من غير Jobs.
- تشغيل `php artisan serve` بالـ PHP الافتراضي في Laragon: لازم PHP 8.3 (`C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe`) لأن الافتراضي 8.1 ومش بيكفي متطلبات Composer.

## الخطوة الجاية
انتظار موافقة المستخدم على المرحلة 5، ثم البدء في المرحلة 6 (رفع Excel الجماعي: قراءة الشيت، إنشاء/تحديث المنتجات، Jobs في الطابور مع إيقاف/استكمال وعرض التقدم).

## طريقة تجربة المرحلة 5
1. شغّل السيرفر بالـ PHP 8.3 وادخل على `http://127.0.0.1:8000/#/review` (أو اختار "فتح في شاشة المراجعة" بعد أي بحث من شاشة البحث).
2. هتلاقي المنتجات مقسّمة بتبويبات الحالة مع العدد (يحتاج مراجعة/معتمد/مفيش نتائج/فشل/الكل) وبحث بالاسم أو SKU أو الباركود.
3. اختار منتج: شوف القديم (أصلي من الشيت) vs الجديد (قابل للتعديل) جنب بعض، عدّل أي نص واضغط "حفظ التعديلات".
4. في الصور: اضغط "تعيين كرئيسية" أو ↑/↓ لتغيير الترتيب (أول صورة = الرئيسية، بيتحفظ فورًا)، أو "حذف" (بيسأل تأكيد)، أو "رفع صورة يدوي" (JPG/PNG/WEBP/GIF، أطول ضلع ≥ 800px، ≤ 15MB — هتتعالج وتصبح رئيسية).
5. جرب "التحقق من الصور (Vision)" و"توليد النصوص" (محتاجين مفتاح Gemini في الإعدادات؛ من غير المفتاح هتظهر رسالة عربية واضحة).
6. اضغط "اعتماد المنتج" (لازم الاسمين عربي/إنجليزي) وشوف التحذيرات لو مفيش صور أو فيه صور معلّمة؛ تقدر ترجّع المنتج للمراجعة بـ "إلغاء الاعتماد".

## القرارات
- Laravel 13 (أحدث إصدار) + Vue 3 + MySQL + Queue database + Tailwind 4 + Vite 8.
- مفيش باركود في الشيت الحالي، فالبحث بالاسم مع fallback؛ الباركود اختياري وما بيتخترعش.
- مفاتيح الـ API في `.env` فقط (تُعدّل من شاشة الإعدادات عن طريق `EnvFileWriter`)، وباقي الإعدادات في جدول `settings`.
- `maatwebsite/excel` (4.x) للقراءة والتصدير بدل PhpSpreadsheet المباشر.
- كل الأعمدة الأصلية للصف بتتخزن في `products.original_data` (JSON) للحفاظ على القيم كنص وللمقارنة في المراجعة والتصدير.
- الواجهة عربية RTL والاتجاه من اليمين لليسار.
- البحث بالباركود يقبل التطابق الحرفي فقط (مقارنة GTIN-14 canonical)؛ أي باركود مختلف من المزود يُرفض.
- استعلامات الويب: حتى 2 استعلام (إنجليزي + عربي) واستعلام صور واحد افتراضيًا (`SERPER_MAX_WEB_QUERIES` / `SERPER_MAX_IMAGE_QUERIES`).
- الكاش في جدول `search_cache` لمدة 30 يوم افتراضيًا (`SEARCH_CACHE_TTL_DAYS`).
- rembg متثبت في venv منفصل: `storage/rembg-venv` (Python 3.13 من `C:\laragon\bin\python\python-3.13`؛ Python 3.15 الافتراضي مفيهوش wheels لـ scikit-image/onnxruntime). `REMBG_PYTHON` في `.env` بيشاور على `storage/rembg-venv/Scripts/python.exe`. المجلد مستثنى من git في `.gitignore`.
- موديلات rembg بتتحمل تلقائيًا أول مرة في `C:\Users\lyvoo\.rembg\models` (حوالي 179MB لـ `isnet-general-use` و973MB لـ `birefnet-general`).
- `birefnet-general` أبطأ بكتير على CPU (~45 ثانية للصورة الكبيرة) من `isnet-general-use` (~5 ثواني)؛ الترتيب قابل للتغيير من `REMBG_MODELS` في `.env` (مثلًا `REMBG_MODELS=isnet-general-use,birefnet-general` للسرعة).
- قص الحواف الشفافة قبل الدمج عشان المنتج ياخد هامش 8% الحقيقي مع الحفاظ على عدم التكبير (لو المنتج أصغر من المسموح بيفضل بمقاسه الأصلي).
- صور Open Facts بتتحول من `.400.jpg` لـ `.full.jpg` وقت البحث عشان تعدي شرط الـ 800px.
- Gemini: موديل `gemini-3.8-flash` افتراضيًا (تم التحقق من توثيق Google Gemini API وقت التنفيذ؛ Structured outputs بـ `responseMimeType=application/json` + `responseSchema`، والـ vision بيبعت الصور `inline_data` JPEG مصغّرة لأقصى ضلع 1024). التكلفة التقديرية `GEMINI_COST_PER_CALL_USD=0.002` للاستدعاء (تُعرض فقط كتقدير) والحد المحلي 15 استدعاء/دقيقة (`GEMINI_RATE_PER_MINUTE`) قابل للرفع حسب خطة الحساب.
- الصورة المرجعية (`MainImageLink`) بتتحمّل بنفس الـ SafeImageDownloader (حماية SSRF + حد 10MB) قبل إرسالها لـ Gemini؛ لو فشل تحميلها أو كانت غير آمنة يتم التحقق ببيانات المنتج وصور المرشحين فقط مع تنبيه في النتيجة.
- Vision threshold قابل للتعديل من الإعدادات (`vision_match_threshold` افتراضي 0.85): أقل من الحد أو `is_match=false` = `needs_review`. النصوص بتتولد من حقول المنتج و`product_sources` فقط، والمصادر المستخدمة بتتخزن في `products.text_sources` (روابط غير موجودة في المصادر المحفوظة تُرفض).
- المراجعة: الاعتماد بيشترط الاسمين عربي وإنجليزي (422 لو ناقص)؛ ممكن اعتماد منتج بدون صور بس بتحذير؛ أي صور معلّمة (`needs_review`) بتظهر كتحذير قبل الاعتماد؛ الصور المرفوضة/الفاشلة مش بتتحذف تلقائيًا (تظهر في قسم منفصل وتقدر تحذفها يدويًا).
- رفع الصورة اليدوي بيعالج بنفس pipeline (rembg → خلفية بيضاء 1200×1200) ولو فشل كل الموديلات بيحفظ الأصل على خلفية بيضاء معلّم `rembg_failed_used_original` + `cutout_bg_not_removed` بدل ضياع الصورة. الصورة الجديدة تبقى الرئيسية وترتيب الصور بيتظبط بحيث أول صورة = الرئيسية؛ المنتج المعتمد لو اترفعت له صورة يدوي يرجع `needs_review`.
- `original_data` القديمة للشيت متتعدلش أبدًا من شاشة المراجعة؛ التعديل على الحقول الجديدة فقط والتصدير هيستخدم الحقول الجديدة للمنتجات المعتمدة فقط.

## سجل التحديثات
- 2026-12-17: المرحلة 5 (شاشة المراجعة) — `ProductReviewService`/`ProductReviewController` (قائمة بفلاتر وبحث وcounts وترقيم، تفاصيل قديم vs جديد/صور/مصادر/تحذيرات، تعديل 6 حقول نصية + رابط مرجعي، اعتماد/إلغاء اعتماد)، إدارة الصور (`setMain`/`reorder`/`deleteImage`/`addManualImage` + حذف الملفات + ضمان الرئيسية)، endpoints جديدة في `routes/api.php` مع throttle للرفع، `Review.vue` كاملة مع `?product=` + زر من `SingleSearch.vue`، `api.js` يدعم `FormData`، اختبارات `ProductReviewTest` (8 اختبارات) وإصلاح `applyOrder` وعزل `SettingsTest` عن `.env`. 75 اختبار ناجح (773 assertion) + build + smoke test HTTP (قائمة/تفاصيل/صورة معالجة 200/اعتماد→إلغاء).
- 2026-12-17: إضافة مفتاح Serper في `.env` (من شاشة الإعدادات/`.env` فقط) والتحقق من ظهوره في `GET /api/settings` (configured=true) وتجربة بحث حقيقية للباركود `8006540833933` مع اسم Bionnex Perfederm Cracked Heel Cream 50 ml → product#8 `needs_review`، 19 web results + 10 image candidates، 3 استدعاءات Serper بتكلفة تقديرية $0.004 وبدون أخطاء API. مفتاح Gemini لسه فاضي.
- 2026-12-17: المرحلة 4 (Vision + النصوص) — `GeminiClient` + `ProductVisionVerifier` + `ProductTextGenerator` + `ProductAiController` + endpoints `POST /api/products/{product}/verify-images` و`POST /api/products/{product}/generate-text` + migration `text_sources`/`text_generated_at` + UI في `SingleSearch.vue` + إعدادات Gemini/vision/text في `config/snapcode.php` و`.env(.example)` + تحديث `.env` الموجود بالمتغيرات الجديدة. 67 اختبار ناجح (601 assertion) + `npm run build` ناجح. متجربش اتصال Gemini حقيقي (مفتاح فاضي) — اختبارات mocks لكل الحالات (نجاح/ثقة منخفضة/عدم تطابق/رفض رابط داخلي/مفتاح ناقص/رد غير صالح/كاش/ناتج فاضي).
- 2026-12-17: مراجعة كود شاملة بعد المرحلة 3 — إصلاح بيئة rembg تحت `artisan serve` (WinError 10106)، إعادة محاولة الصور الفاشلة عند إعادة التشغيل، دعم `image_public_base_url` في الروابط، تفريغ الإعدادات الاختيارية بـ `null`، تصحيح `is_main`، تقوية فحص IPv4-mapped IPv6/6to4/Teredo/NAT64، تثبيت IPv6 في curl، تحديث حالة المنتج في الواجهة بعد المعالجة. 58 اختبار ناجح (489 assertion) + build + تجربة HTTP حقيقية (بحث + معالجة صور product#4).
- 2026-12-17: المرحلة 3 — معالجة الصور: تنزيل آمن مع SSRF guard (DNS resolver قابل للـ mock + فحص IPv4/IPv6 + إعادة فحص الـ redirects + تثبيت IP)، فلترة التالف/الصغير/التكرار بـ pHash، rembg (`birefnet-general` → `isnet-general-use`) عبر Python script في venv، دمج على أبيض 1200×1200 بهامش 8% بدون تكبير، تمييز القصّات السيئة/المنتجات البيضاء للمراجعة، اختيار 3-5 صور، endpoints + زر في `SingleSearch.vue`، 56 اختبار ناجح (467 assertions) + build + تجربتين حقيقيتين بـ isnet و birefnet.
- 2026-12-17: المرحلة 2 — البحث عن منتج واحد: التحقق من الباركود، Open Facts v3 (Beauty → Food → Products) بتطابق حرفي، SerperProvider (ويب + صور) خلف واجهة، SearchQueryBuilder مع إزالة الأكواد الملحقة، كاش/rate limit/retries/backoff/تسجيل تكلفة، `POST /api/search` مع idempotency، شاشة `SingleSearch.vue`، 37 اختبار ناجح (246 assertions) + build + تجربة حقيقية للباركود 3560070791460 على Open Beauty Facts.
