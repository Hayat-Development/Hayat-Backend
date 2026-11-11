<?php

return [
    'before_or_equal' => 'يجب أن يكون :attribute تاريخًا سابقًا لـ :date أو مساويًا له.',
    'confirmed' => 'تأكيد :attribute غير متطابق.',
    'date_format' => 'يجب أن يطابق :attribute الصيغة :format.',
    'email' => 'يجب أن يكون :attribute عنوان بريد إلكتروني صالحًا.',
    'in' => 'القيمة المحددة في :attribute غير صالحة.',
    'max' => [
        'string' => 'يجب ألا يزيد :attribute عن :max حرفًا.',
    ],
    'min' => [
        'string' => 'يجب ألا يقل :attribute عن :min أحرف.',
    ],
    'password' => [
        'letters' => 'يجب أن تحتوي :attribute على حرف واحد على الأقل.',
        'mixed' => 'يجب أن تحتوي :attribute على حرف كبير وحرف صغير على الأقل.',
        'numbers' => 'يجب أن تحتوي :attribute على رقم واحد على الأقل.',
        'symbols' => 'يجب أن تحتوي :attribute على رمز واحد على الأقل.',
        'uncompromised' => 'ظهرت :attribute في تسريب بيانات؛ اختر قيمة أخرى.',
    ],
    'regex' => 'صيغة :attribute غير صحيحة.',
    'required' => 'حقل :attribute مطلوب.',
    'string' => 'يجب أن يكون :attribute نصًا.',
    'unique' => ':attribute مستخدم مسبقًا.',
    'uuid' => 'يجب أن يكون :attribute معرّف UUID صالحًا.',

    'custom' => [],

    'attributes' => [
        'name' => 'الاسم',
        'email' => 'البريد الإلكتروني',
        'phone' => 'رقم الجوال',
        'national_id' => 'رقم الهوية',
        'password' => 'كلمة المرور',
        'password_confirmation' => 'تأكيد كلمة المرور',
        'blood_type' => 'فصيلة الدم',
        'city' => 'المدينة',
        'area' => 'المنطقة',
        'last_donation_date' => 'تاريخ آخر تبرع',
        'login' => 'البريد الإلكتروني أو رقم الجوال',
        'device_name' => 'اسم الجهاز',
        'challenge_id' => 'معرّف عملية التحقق',
        'code' => 'رمز التحقق',
        'token' => 'رمز الاستعادة',
    ],
];
