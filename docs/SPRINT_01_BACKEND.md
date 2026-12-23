# حياة — السبرنت الأول (Laravel Backend)

تاريخ التسليم: 11 نوفمبر 2026  
النطاق: الحسابات، المصادقة، الصلاحيات الأساسية، وبنية المؤسسات.  
الواجهة الأمامية: خارج هذا المستودع، وتتصل عبر REST API تحت المسار `/api/v1`.

## 1. القرار المعماري

- Laravel API فقط، بدون React أو Blade ضمن السبرنت.
- استخدام Laravel Sanctum الرسمي للتوكنات، بدون حزم صلاحيات أو JWT إضافية.
- ثلاثة أدوار فقط:
  - `donor`: متبرع.
  - `system_admin`: مدير النظام.
  - `organization_representative`: ممثل مؤسسة.
- التسجيل العام ينشئ متبرعًا فقط. لا يقبل الـAPI حقل `role` من المستخدم.
- المؤسسة الواحدة تدعم عدة ممثلين، ولها ممثل أساسي واحد من خلال `primary_representative_id`. صفة "الأساسي" ليست Role رابعًا.
- البريد والإشعارات تعمل من خلال Queue حتى لا ينتظر طلب الـAPI إرسال البريد.

## 2. ما أُزيل من فكرة الـMVP التجريبي

- لا توجد بيانات دخول تجريبية أو حسابات Demo داخل الـAPI.
- لا يوجد بريد تجريبي أو رمز تحقق ثابت.
- لا يوجد تخزين حسابات أو صلاحيات في `localStorage`؛ المرجع الحقيقي هو قاعدة البيانات.
- لا يختار المستخدم المؤسسة أو دور ممثل المؤسسة أثناء التسجيل العام.
- لا توجد قائمة مؤسسات وهمية أو تحديد موقع وهمي.
- لم تُنقل شاشات الحملات، الاحتياجات، المطابقة، التبرعات، التنبيهات والتقارير إلى السبرنت الأول؛ ستُبنى على الأساس الحالي في سبرنتات المجال اللاحقة.

## 3. قواعد التسجيل

| الحقل | القاعدة |
|---|---|
| `name` | مطلوب، من 3 إلى 120 حرفًا |
| `email` | مطلوب، فريد، صيغة RFC صحيحة، وفحص MX/DNS للنطاق مفعّل افتراضيًا |
| `phone` | مطلوب، 10 أرقام بالضبط، ويبدأ بـ `059`، وفريد |
| `national_id` | مطلوب، 9 أرقام بالضبط، وفريد |
| `password` | 8 أحرف على الأقل، حرف كبير وصغير ورقم، مع `password_confirmation` |
| `blood_type` | اختياري: `O+`, `O-`, `A+`, `A-`, `B+`, `B-`, `AB+`, `AB-` |
| `city` | مطلوب، حتى 100 حرف |
| `area` | مطلوب، حتى 100 حرف |
| `last_donation_date` | اختياري بصيغة `YYYY-MM-DD`، وليس في المستقبل |

الأرقام العربية والفارسية تُحوّل تلقائيًا إلى أرقام إنجليزية قبل الفحص؛ لذلك يقبل النظام مثلًا `٠٥٩١٢٣٤٥٦٧` ويخزنه `0591234567`.

التحقق من أن البريد "حقيقي" له مستويان:

1. التأكد من أن النطاق لديه سجلات بريد DNS/MX؛ لذلك لا يقتصر النظام على Gmail، بل يقبل أي مزود بريد صالح.
2. إثبات ملكية صندوق البريد من خلال رمز OTP. فحص MX لا يثبت وحده وجود الصندوق المحدد.

يمكن التحكم بفحص DNS من `HAYAT_REQUIRE_EMAIL_DNS`، ويجب أن يبقى `true` في الإنتاج.

## 4. عقد الـAPI لمطور React

أرسل في كل الطلبات:

```http
Accept: application/json
Content-Type: application/json
```

وعند استعمال مسار محمي:

```http
Authorization: Bearer {token}
```

### 4.1 إنشاء حساب متبرع

`POST /api/v1/auth/register`

```json
{
  "name": "أحمد محمد",
  "email": "ahmad@gmail.com",
  "phone": "0591234567",
  "national_id": "123456789",
  "password": "Password1",
  "password_confirmation": "Password1",
  "blood_type": "O+",
  "city": "غزة",
  "area": "الرمال",
  "last_donation_date": "2026-01-15"
}
```

النجاح: `201 Created`

```json
{
  "message": "تم إنشاء الحساب. يرجى تأكيد البريد الإلكتروني.",
  "data": {
    "challenge_id": "uuid",
    "email": "ah***@gmail.com",
    "expires_in_seconds": 600
  }
}
```

يجب أن تحفظ الواجهة `challenge_id` مؤقتًا للخطوتين التاليتين، ولا يصدر توكن قبل تأكيد البريد وتسجيل الدخول.

### 4.2 تأكيد البريد

`POST /api/v1/auth/email/verify`

```json
{
  "challenge_id": "uuid-from-register",
  "code": "123456"
}
```

الرمز مكوّن من 6 أرقام، صلاحيته 10 دقائق، والحد الأقصى 5 محاولات. نجاح الطلب يفعّل الحساب، ثم تنتقل الواجهة إلى تسجيل الدخول.

### 4.3 إعادة إرسال رمز التحقق

`POST /api/v1/auth/email/resend`

```json
{
  "challenge_id": "uuid-from-register"
}
```

النجاح: `202 Accepted`. إعادة الإرسال تُبطل الرمز القديم، مع انتظار 60 ثانية بين الإرسالات.

### 4.4 تسجيل الدخول

`POST /api/v1/auth/login`

يقبل البريد أو رقم الجوال في الحقل نفسه:

```json
{
  "login": "0591234567",
  "password": "Password1",
  "device_name": "react-web"
}
```

النجاح: `200 OK`

```json
{
  "message": "تم تسجيل الدخول بنجاح.",
  "data": {
    "token": "plain-text-sanctum-token",
    "token_type": "Bearer",
    "expires_at": "ISO-8601",
    "user": {
      "id": 1,
      "name": "أحمد محمد",
      "email": "ahmad@gmail.com",
      "phone": "0591234567",
      "national_id_masked": "*****6789",
      "role": "donor",
      "status": "active",
      "dashboard_key": "donor",
      "donor_profile": {},
      "organization": null
    }
  }
}
```

القيمة `dashboard_key` التي تعتمد عليها React في التوجيه:

| الدور | `dashboard_key` |
|---|---|
| متبرع | `donor` |
| مدير النظام | `system_admin` |
| ممثل مؤسسة | `organization` |

أكواد المنع المهمة:

- `EMAIL_NOT_VERIFIED`
- `ACCOUNT_SUSPENDED`
- `ACCOUNT_INACTIVE`
- `ORGANIZATION_MEMBERSHIP_INACTIVE`
- `ORGANIZATION_SUSPENDED`
- `INVALID_CREDENTIALS`

### 4.5 المستخدم الحالي

`GET /api/v1/auth/me` — محمي بـ Bearer token.

يرجع نفس كائن المستخدم الحالي مع ملف المتبرع أو المؤسسة حسب الدور.

### 4.6 تسجيل الخروج

`POST /api/v1/auth/logout` — محمي بـ Bearer token.

يحذف التوكن الحالي فقط، ولا يخرج الجلسات الموجودة على أجهزة أخرى.

### 4.7 نسيت كلمة المرور

`POST /api/v1/auth/forgot-password`

```json
{
  "email": "ahmad@gmail.com"
}
```

يرجع `202 Accepted` بالرسالة العامة نفسها سواء كان البريد موجودًا أم لا، لمنع كشف الحسابات المسجلة.

### 4.8 تعيين كلمة مرور جديدة

`POST /api/v1/auth/reset-password`

```json
{
  "email": "ahmad@gmail.com",
  "token": "token-from-email-link",
  "password": "NewPassword2",
  "password_confirmation": "NewPassword2"
}
```

عند النجاح تُلغى جميع توكنات المستخدم القديمة.

### 4.9 فصائل الدم

`GET /api/v1/lookups/blood-types`

مسار عام يعيد الخيارات الثمانية، إضافة إلى خيار "لا أعرف فصيلة دمي" بقيمة `null`.

## 5. شكل الأخطاء

خطأ التحقق: `422 Unprocessable Entity`

```json
{
  "message": "البيانات المدخلة غير صالحة.",
  "code": "VALIDATION_ERROR",
  "errors": {
    "phone": ["يجب أن يتكون رقم الجوال من 10 أرقام ويبدأ بـ 059."]
  }
}
```

الأنواع العامة:

- `401 UNAUTHENTICATED`: لا يوجد توكن صالح.
- `403`: الحساب أو العضوية أو المؤسسة غير مسموح لها بالدخول.
- `404 NOT_FOUND`: المورد غير موجود.
- `422 VALIDATION_ERROR`: البيانات غير صالحة.
- `429 RATE_LIMITED`: تجاوز الحد المسموح للطلبات.

## 6. حدود الطلبات Rate Limits

| العملية | الحد |
|---|---|
| API المحمي وفصائل الدم | 60 طلبًا/دقيقة لكل مستخدم أو IP |
| التسجيل | 5 طلبات/ساعة لكل IP |
| تسجيل الدخول | 5 محاولات/دقيقة لكل login + IP |
| فحص OTP | 5 محاولات/دقيقة لكل challenge + IP |
| إعادة OTP | طلب/دقيقة و5 طلبات/ساعة لكل challenge + IP |
| نسيت كلمة المرور | 3 طلبات/ساعة لكل email + IP |
| تنفيذ إعادة كلمة المرور | 5 طلبات/ساعة لكل IP |

## 7. قاعدة البيانات

- `users`: بيانات الدخول، الدور، الحالة، الهاتف والهوية.
- `donor_profiles`: فصيلة الدم، مصدرها، المدينة، المنطقة وآخر تبرع.
- `institutions`: المؤسسة وحالتها والممثل الأساسي.
- `organization_memberships`: يسمح بعدة ممثلين للمؤسسة ويربط كل ممثل بعضويته.
- `email_verification_codes`: OTP مخزّن كـ Hash، مع وقت الانتهاء والمحاولات والاستهلاك.
- `personal_access_tokens`: توكنات Sanctum مع وقت انتهاء.
- جداول Laravel الأساسية: Queue، Cache، Sessions وPassword Reset.

ملاحظات الحماية:

- كلمة المرور Hash ولا تُخزّن كنص.
- رقم الهوية مشفّر داخل قاعدة البيانات.
- فحص تكرار الهوية يتم بواسطة HMAC fingerprint منفصل؛ لا يحتاج فك تشفير كل السجلات.
- الـAPI لا يعيد رقم الهوية كاملًا، بل آخر أربعة أرقام فقط.
- التوكن الافتراضي ينتهي بعد 10080 دقيقة (7 أيام)، ويمكن تغييره عبر `HAYAT_ACCESS_TOKEN_EXPIRATION`.
- الحساب الموقوف أو المؤسسة الموقوفة تفقد الوصول فورًا حتى لو كان لديها توكن سابق.

## 8. إنشاء أول مدير نظام

لأسباب أمنية لا يوجد تسجيل Admin من الواجهة. شغّل الأمر التفاعلي:

```bash
php artisan hayat:make-admin
```

سيطلب الاسم والبريد والجوال والهوية وكلمة المرور، ويطبّق قواعد التحقق والتكرار نفسها. حسابات ممثلي المؤسسات ستنشأ لاحقًا من تدفق إدارة المؤسسة/الدعوات، وليس من التسجيل العام.

## 9. التشغيل المحلي

الإنتاج على Render يستخدم PostgreSQL. يمكن إبقاء MySQL المحلي أثناء التطوير لأن migrations والكود لا يعتمدان على أوامر خاصة بمحرك واحد:

```bash
composer install
php artisan migrate
php artisan serve
php artisan queue:work
```

اضبط على الأقل في `.env`:

```dotenv
APP_NAME=Hayat
APP_LOCALE=ar
FRONTEND_URL=http://localhost:3000

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=hayat
DB_USERNAME=postgres
DB_PASSWORD=
DB_SSLMODE=prefer

HAYAT_REQUIRE_EMAIL_DNS=true
HAYAT_ACCESS_TOKEN_EXPIRATION=10080
QUEUE_CONNECTION=database
```

محليًا يبقى `MAIL_MAILER=log` لتجنب إرسال رسائل بالخطأ. على Render يستخدم النظام `MAIL_MAILER=brevo` ويرسل OTP واستعادة كلمة المرور عبر Brevo HTTPS API. تصميم الرسائل الحالي أولي، ويمكن تحسين القوالب لاحقًا دون تغيير الاتصال.

## 10. التحقق المنفذ

- جميع migrations مطبّقة بنجاح محليًا، وإعداد Render يشغّلها تلقائيًا على PostgreSQL عند النشر.
- تم اختبار التسجيل، تطبيع الأرقام العربية، منع التكرار، DNS، OTP الصحيح والخاطئ والمنتهي وإعادة الإرسال.
- تم اختبار الدخول بالبريد والجوال، الأدوار، إيقاف الحساب والمؤسسة، Sanctum، تسجيل الخروج وRate Limit.
- تم اختبار نسيت/إعادة كلمة المرور وإلغاء التوكنات القديمة.
- تم اختبار أمر إنشاء مدير النظام.
- نتيجة التسليم: **19 اختبارًا ناجحًا، 107 assertions**.

لتشغيل التحقق:

```bash
php artisan test
```
