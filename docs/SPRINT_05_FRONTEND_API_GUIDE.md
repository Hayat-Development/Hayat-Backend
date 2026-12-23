# حياة | دليل API للفرونت — السبرنت الخامس

عنوان Render هو `https://hayat-backend-lh8k.onrender.com/api/v1`. تعمل المسارات التالية على Render بعد نشر نسخة الباك الجديدة وتشغيل ترحيلات قاعدة البيانات. عنوان التطوير المحلي الافتراضي هو `http://127.0.0.1:8000/api/v1`.

أضف المسارات أدناه إلى عنوان الـAPI. أرسل `Accept: application/json` و`Authorization: Bearer <token>` للمسارات المحمية. أرسل `Content-Type: application/json` مع أجسام الطلبات. اقرأ دور المستخدم من `GET /auth/me`. المتبرع يستخدم مسارات `/donor`، والممثل الرسمي والموظف يستخدمان مسارات `/bank` ضمن مؤسستهما.

## المتبرع

| المسار | المطلوب من الفرونت |
| --- | --- |
| `GET /donor/active-commitment` | استدعِه عند فتح اللوحة. إذا كان `data: null` اعرض الطلبات المطابقة. إذا رجع كائن طلب اعرض بطاقة التنسيق الجاري ورابط التفاصيل. |
| `GET /donor/requests` | اعرض الطلبات المطابقة. يقبل `q` و`page` و`sort=latest/oldest`. يعيد قائمة فارغة عند وجود تنسيق جارٍ. |
| `GET /donor/requests/{id}` | اعرض المؤسسة وموقعها وفصيلتها المطلوبة والوحدات والأولوية وتعليمات الحضور. بيانات المؤسسة تحت `bank`، وتشمل `bank.phone` إن كان متاحًا. راعِ `bank_available` و`status` و`cancel_reason`. |
| `PUT /donor/requests/{id}/response` | أرسل `{"status":"accepted"}` أو `{"status":"declined"}` أو `{"status":"withdrawn"}`. اطلب تأكيدًا قبل التراجع وعطّل الإجراء أثناء الإرسال. |

استخدم `my_response` لعرض رد المستخدم، و`can_accept` و`can_decline` و`can_withdraw` لتحديد الأزرار. بعد نجاح العملية أظهر رسالة نجاح مؤقتة وأعد تحميل التفاصيل والتنسيق الجاري. مثال رد إجراء:

```json
{
  "data": {
    "id": 91,
    "request_id": 17,
    "status": "accepted",
    "responded_at": "2026-12-15T10:00:00.000000Z",
    "released_at": null,
    "is_active": true
  }
}
```

تظل الاستجابة المقبولة محفوظة بعد تحرير التنسيق، ويصبح `is_active: false` ويظهر `released_at`. حقل `confirmed_donations` يخص التبرع المؤكد ويظل صفرًا في هذا السبرنت.

## فريق المؤسسة

| المسار | المطلوب من الفرونت |
| --- | --- |
| `GET /bank/requests` و`GET /bank/requests/{id}` | اعرض `accepted_count` بعنوان «القبولات الجارية» إلى جانب بيانات الطلب الحالية. |
| `POST /bank/requests` | إرسال `blood_type` و`units` و`priority` مع `notes` اختياريًا. الرد `201` مع الطلب. المؤسسة تُحدد من الجلسة. |
| `PATCH /bank/requests/{id}` | إرسال الحقول المتغيرة و`reason` من 5 إلى 400 حرف. |
| `POST /bank/requests/{id}/cancel` | إرسال `{"reason":"سبب الإلغاء"}`. يحرر التنسيق المرتبط بالطلب ويُشعر الأطراف المعنية. |
| `GET /bank/requests/{id}/candidates` | يدعم `q` و`blood_type` و`page`. اعرض الدعوة فقط عندما يكون `can_invite: true`. |
| `POST /bank/requests/{id}/invitations` | أرسل `{"donor_id":42}`. الرد `201` للدعوة الجديدة و`200` عند إعادة نفس الدعوة، ويحتوي `data.id` و`data.request_id` و`data.donor_id`. حدّث المرشحين بعد الإرسال. |
| `GET /bank/requests/{id}/responses` | اعرض اسم المتبرع من `donor.name`، والحالة والتاريخ من حقول الاستجابة، وميّز القبول الجاري بواسطة `is_active`. يقبل `q` و`status=accepted/declined/withdrawn` و`sort` و`page`. |
| `GET /bank/donors` | لتبويب «المتبرعين الجدد» أرسل `pending=1`. البحث يقبل `q` و`field=all/name/blood_type/phone/area` و`page`. بعد اعتماد الفصيلة حدّث قائمة الجدد. |
| `PATCH /bank/donors/{id}/donation-history` | لحفظ التاريخ أرسل `history_status: recorded` مع `last_donation_date` بصيغة `YYYY-MM-DD`، أو `history_status: never_donated`. لاعتماد الفصيلة أرسل `{"blood_type":"O+"}` بحساب الممثل الرسمي. يمكن دمج الاعتماد وتأكيد السجل في طلب واحد. |

الفصائل المدعومة هي `O-` و`O+` و`A-` و`A+` و`B-` و`B+` و`AB-` و`AB+`. استخدم `URLSearchParams` حتى يترمّز رمز `+` في الفلاتر. المطابقة في الباك تشمل نفس المدينة، اعتماد الفصيلة، التوفر والظهور، وتأكيد سجل التبرع وفترة الانتظار.

## الإشعارات

| الإجراء | المتبرع | المؤسسة |
| --- | --- | --- |
| القائمة | `GET /donor/notifications` | `GET /bank/notifications` |
| تحديد إشعار كمقروء | `PATCH /donor/notifications/{id}/read` | `PATCH /bank/notifications/{id}/read` |
| تحديد الكل كمقروء | `PATCH /donor/notifications/read-all` | `PATCH /bank/notifications/read-all` |

اعرض الأحدث أولًا مع `sort=latest` و`page`. استخدم `meta.unread_count` للعداد. صندوق المؤسسة وحالة القراءة مشتركان بين فريقها. مسارا القراءة لا يحتاجان جسمًا. يردّ تحديث إشعار واحد بـ`data.id` و`data.read` و`data.unread_count`. يردّ تحديد الكل بـ`data.updated` و`data.unread_count`.

مثال عنصر إشعار:

```json
{
  "id": 8,
  "type": "blood_type_verified",
  "request_id": null,
  "title": "تم اعتماد فصيلة دمك",
  "body": "اعتمدت المؤسسة فصيلة دمك O+.",
  "read": false,
  "created_at": "2026-12-15T10:00:00.000000Z"
}
```

- إشعارات الطلبات مثل `matching_request` و`donation_invitation` و`response_accepted` و`response_declined` و`response_withdrawn` و`request_cancelled` و`bank_suspended` تحمل `request_id`. افتح تفاصيل الطلب بحسب دور صاحب الإشعار، وعلّمه كمقروء عند فتحه.
- إشعارا `account_activated` و`blood_type_verified` يحملان `request_id: null`. افتح الملف الشخصي للمتبرع. تفعيل الحساب ينشئ إشعارًا مرة واحدة بعد نجاح التحقق من البريد، واعتماد الفصيلة ينشئ إشعارًا عند أول اعتماد أو تغيير الفصيلة المعتمدة. إعادة حفظ نفس الفصيلة لا تكرر الإشعار.
- شكل القوائم هو `{"data":[...],"meta":{"page":1,"per_page":20,"total":1,"last_page":1}}`. قوائم الإشعارات تضم أيضًا `meta.unread_count`.

## الأخطاء وحالات الربط

- `401` انتهاء الجلسة، و`403` منع الصلاحية أو إيقاف الحساب أو المؤسسة. اعرض الرسالة ووجّه المستخدم حسب الحالة.
- `404 REQUEST_NOT_FOUND` أو `NOTICE_NOT_FOUND` عند الحذف أو الخروج عن النطاق. وفّر العودة للقائمة.
- `409 REQUEST_CLOSED` أو `DONOR_NOT_ELIGIBLE` أو `NO_ACTIVE_RESPONSE`. اعرض الرسالة وحدّث البيانات والأزرار.
- `409 ACTIVE_COMMITMENT` يشير إلى تنسيق قائم. إذا رجع `data.request_id` اعرض رابط تفاصيله.
- `409 ACTIVE_RESPONSES` يمنع تغيير فصيلة طلب عند وجود تنسيق جارٍ.
- `422` لمدخلات غير صالحة. اعرض `errors[field][0]` عند الحقل و`message` للأخطاء العامة. عند `BANK_PROFILE_INCOMPLETE` وضّح دور الأدمن في استكمال موقع المؤسسة.
- للتحقق من الربط جرّب القبول والتراجع من حساب متبرع مطابق، إرسال الدعوة مرتين، فتح إشعار طلب وإشعار حساب، وتأكيد أن موظف مؤسسة ثانية ما بقدر يقرأ استجابات الطلب أو إشعارات المؤسسة.
