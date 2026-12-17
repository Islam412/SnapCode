# SnapCode

موقع لتحسين بيانات وصور المنتجات (مستحضرات تجميل وعناية شخصية) بالسوق المصري.

## التشغيل

- PHP 8.3 (فعّل `extension=zip` في `php.ini`)، Composer 2، MySQL 8.4، Node 26، Python 3 (لـ `rembg` في مرحلة الصور).
- شغّل MySQL في Laragon (أو `mysqld.exe --defaults-file="C:\laragon\bin\mysql\mysql-8.4.3-winx64\my.ini"`).
- قاعدة البيانات: `snapcode` (utf8mb4).

```bash
composer install
copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan storage:link
npm install
npm run build
php artisan serve --host=127.0.0.1 --port=8000
```

ثم افتح `http://127.0.0.1:8000` — صفحة الإعدادات على `http://127.0.0.1:8000/settings`.

للتطوير مع Vite: `npm run dev` في تيرمنال و `php artisan serve` في تيرمنال تاني.
لتشغيل الـ queue worker (بعد مرحلة البحث): `php artisan queue:work`.

## الاختبارات

```bash
php artisan test
```

## الملفات المهمة

- `PROMPT.md` / `PLAN.md` / `PROGRESS.md` — المتطلبات والخطة والحالة.
- `storage/samples/DRAFTTTTTT_omar_22.xlsx` — ملف العينة (717 منتج، 39 عمود، بدون باركود).
- `config/snapcode.php` — إعدادات التطبيق (المفاتيح من `.env` فقط).
- `app/Services/SettingsService.php` و `EnvFileWriter.php` — إدارة الإعدادات وتعديل `.env`.
