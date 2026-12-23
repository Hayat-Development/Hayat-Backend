# نشر Hayat API على Render

هذا الإعداد مخصص لنسخة التجربة الحالية:

- Laravel داخل Docker Web Service.
- PostgreSQL مُدار من Render.
- المنطقة `Frankfurt` لكل من التطبيق وقاعدة البيانات.
- خطة مجانية للتجربة فقط.
- البريد يُرسل من Brevo عبر HTTPS API، بدون SMTP أو Background Worker.

## لماذا PostgreSQL؟

Render يوفر PostgreSQL كخدمة مُدارة ويربطه بالتطبيق عبر شبكة داخلية و`DATABASE_URL`. الملف `render.yaml` ينشئ قاعدة `hayat-postgres` ويربطها بخدمة `hayat-api` تلقائيًا.

الخطة المجانية مناسبة للتجربة فقط:

- تنتهي قاعدة PostgreSQL المجانية بعد 30 يومًا.
- سعتها 1 GB ولا تحتوي نسخًا احتياطية.
- خدمة الويب تنام بعد 15 دقيقة من عدم الاستخدام وقد تحتاج قرابة دقيقة لأول طلب.
- لا يوجد Shell/SSH لخدمة الويب المجانية.

قبل إطلاق الموقع الرسمي يجب ترقية قاعدة البيانات وخدمة الويب إلى خطط مدفوعة مناسبة وتفعيل النسخ الاحتياطي.

## الملفات الجاهزة

- `Dockerfile`: PHP 8.3 + Nginx + PHP-FPM + PostgreSQL driver.
- `docker/start.sh`: يخزن إعدادات Laravel مؤقتًا وينفذ migrations ثم يشغل الخدمة.
- `render.yaml`: تعريف Web Service وPostgreSQL كـ Blueprint.
- `.dockerignore`: يمنع رفع `.env` و`vendor` والملفات المحلية إلى صورة Docker.

## 1. إنشاء APP_KEY

نفّذ محليًا:

```bash
php artisan key:generate --show
```

انسخ الناتج إلى متغير `APP_KEY` في Render. لا ترسله داخل المحادثات ولا تضعه في GitHub.

يجب عدم تغيير `APP_KEY` بعد إدخال بيانات حقيقية، لأنه مستخدم أيضًا في تشفير رقم الهوية.

## 2. رفع المشروع إلى GitHub

Render يحتاج مستودع Git. قبل الرفع تأكد أن الملفات التالية غير موجودة داخل Git:

- `.env`
- كلمات مرور أو API keys.
- مجلد `vendor`.
- مجلد `node_modules`.

## 3. إنشاء Blueprint

من Render Dashboard:

1. اختر **New > Blueprint**.
2. اربط مستودع GitHub الذي يحتوي المشروع.
3. سيقرأ Render ملف `render.yaml`.
4. أدخل القيم التي يطلبها:
   - `APP_KEY`: المفتاح الناتج من Laravel.
   - `FRONTEND_URL`: رابط React المسموح له بالاتصال، مثل `https://example.com` بدون `/` في النهاية.
   - `CORS_ALLOWED_ORIGINS`: روابط الواجهات المسموح لها، مفصولة بفاصلة إذا كانت أكثر من واجهة. مثال: `https://example.com,https://salahghazali.github.io`.
   - `BREVO_API_KEY`: مفتاح Brevo API.
   - `BREVO_FROM_EMAIL`: عنوان Sender مؤكد داخل Brevo.
5. وافق على إنشاء `hayat-api` و`hayat-postgres`.

بعد اكتمال النشر افحص:

```text
https://YOUR-SERVICE.onrender.com/up
https://YOUR-SERVICE.onrender.com/api/v1/lookups/blood-types
```

## 4. قاعدة البيانات

Render يمرر رابط الاتصال في `DATABASE_URL`. التطبيق يدعمه مباشرة ويستخدم:

```dotenv
DB_CONNECTION=pgsql
DB_SSLMODE=require
```

عند بدء كل نسخة جديدة، يحاول `docker/start.sh` الاتصال بقاعدة البيانات ويعيد المحاولة ثم ينفذ:

```bash
php artisan migrate --force
```

## 5. ربط البريد مع Brevo

أنشئ API Key من حساب Brevo، وتأكد أن عنوان المرسل مضاف ومؤكد داخل Brevo. أثناء إنشاء Blueprint سيطلب Render القيم السرية التالية:

```dotenv
BREVO_API_KEY=xkeysib-...
BREVO_FROM_EMAIL=no-reply@your-domain.com
```

لا تضع القيم الحقيقية داخل `render.yaml` أو `.env.example` أو GitHub. أدخلها فقط في Render Environment. الاسم والمهلة مضبوطان في Blueprint:

```dotenv
MAIL_MAILER=brevo
BREVO_FROM_NAME=Hayat
BREVO_TIMEOUT=10
QUEUE_CONNECTION=sync
```

الاتصال يستخدم Brevo API على HTTPS، لذلك يعمل على Render Free ولا يتأثر بحظر SMTP. `QUEUE_CONNECTION=sync` مقصود في النسخة الخفيفة الحالية حتى لا نحتاج Background Worker مدفوع. عند زيادة الاستخدام يمكن إضافة Worker وإعادة القيمة إلى `database`.

بعد النشر، أنشئ حساب متبرع ببريد تستطيع فتحه. وصول OTP يؤكد اتصال Brevo. راجع Brevo Transactional Logs إذا لم تصل الرسالة.

## 6. ملاحظات التشغيل

- السجلات تخرج إلى `stderr` وتظهر مباشرة في Render Logs.
- HTTPS مفروض في بيئة الإنتاج.
- Laravel يثق بـ Render proxy حتى يصل عنوان IP الحقيقي إلى Rate Limiter.
- لا توجد ملفات مستخدمين دائمة في هذا السبرنت، لذلك لا يحتاج Web Service إلى Persistent Disk.
- `CACHE_STORE` و`SESSION_DRIVER` يستخدمان PostgreSQL حتى لا تضيع بيانات Rate Limit عند إعادة تشغيل الحاوية.
