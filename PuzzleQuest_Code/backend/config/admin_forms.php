<?php
$f=fn($name,$label,$type='text',$options=[])=>compact('name','label','type','options');
$form=fn($title,$action,$fields,$note='',$tabs=[])=>compact('title','action','fields','note','tabs');
return [
    2=>[$form('حالة العالم','world',[$f('id','العالم','select',['green_valley','snow_land','desert_ruins']),$f('published','الحالة','select',[['value'=>'0','label'=>'مغلق'],['value'=>'1','label'=>'منشور']])],'لا ينشر عالم بلا محتوى حقيقي.'),$form('إخفاء مرحلة من البدايات الجديدة','level_unpublish',[$f('id','Level ID')],'المحاولات السابقة تبقى مرتبطة بإصدارها.')],
    3=>[$form('رفع حزمة محتوى','content_upload',[$f('archive','ZIP المرحلة','file')],'تحتوي level.json وmanifest.json والصورة والقطع والأقنعة. لا استبدال لأصول منشورة.'),$form('نشر إصدار جاهز','content_publish',[$f('id','Revision UUID'),$f('device_qa','تم قبول الأصول واختبار المحتوى على الأجهزة المطلوبة','checkbox')])],
    4=>[$form('تعديل سعر عرض موجود','offer_price',[$f('id','العرض','select',['hint_pack','shuffle_pack','full_image','starter_pack']),$f('price','Coins','number')],'تُسجل التغييرات ولا تغير الإيصالات السابقة. لا دفع بأموال فعلية.')],
    5=>[$form('تعديل يوم في التقويم','daily_reward',[$f('day','اليوم 1–7','number'),$f('coins','Coins','number'),$f('hints','Hints','number')],'حد الاستلام تاريخ UTC واحد. الغياب يحفظ اليوم التالي.')],
    6=>[$form('حالة حساب اللاعب','player_status',[$f('id','Player ID','number'),$f('status','الحالة','select',['active','suspended'])],'المالك فقط؛ الإيقاف يلغي الجلسات فورًا.')],
    7=>[$form('سعر انتقال المبنى','building_price',[$f('building','المبنى','select',['cottage','windmill']),$f('stage','الحالة الهدف 1–4','number'),$f('price','Coins','number')],'لا انتقال تلقائي بنسبة قطع البازل، ولا مبانٍ إضافية.')],
    9=>[$form('Banner — سياسة العرض والإيقاف الطارئ','banner_ads',[
        $f('enabled','السماح بعرض البانر بعد اعتماد إعلانات Production','select',[
            ['value'=>'0','label'=>'إيقاف البانر'],['value'=>'1','label'=>'السماح بالعرض'],
        ]),
        $f('emergency_stop','الإيقاف الطارئ للبانر','select',[
            ['value'=>'1','label'=>'مفعّل — إيقاف فوري'],['value'=>'0','label'=>'غير مفعّل — السماح بالتشغيل'],
        ]),
        $f('policy_approved','اعتماد سياسة الإعلانات والخصوصية','select',[
            ['value'=>'0','label'=>'لم تُعتمد'],['value'=>'1','label'=>'تمت المراجعة والاعتماد'],
        ]),
        $f('child_directed','هل التطبيق موجّه للأطفال وفق تصنيفه الحقيقي؟','select',[
            ['value'=>'1','label'=>'نعم — منع البانر'],['value'=>'0','label'=>'لا — بعد التحقق من تصنيف الجمهور'],
        ]),
    ],'هذه إعدادات أمان البانر فقط. عدّل وحدات AdMob من النموذج الرئيسي أعلى الصفحة. حفظ أي تغيير هنا يعطّل production_live حتى إعادة الاعتماد. لا تعطّل حماية الأطفال إلا إذا سمحت سياسات الجمهور بذلك.')],
    10=>[$form('الرد على طلب دعم','support_reply',[$f('id','Ticket UUID'),$f('body','الرد','textarea'),$f('state','الحالة','select',['in_progress','waiting_for_player','resolved','closed'])],'الرد محفوظ في التذكرة ويصدر إشعار Inbox.')],
    11=>[$form('نسخة احتياطية مشفرة','backup',[],'احتفظ بـAPP_KEY الأصلي خارج النسخة. لا يحتوي ZIP التثبيت على مفتاحك.'),$form('نسخة تفاضلية لأصول المراحل','backup_incremental',[$f('base','اسم النسخة الكاملة الأساسية (.pqb)'),$f('confirm','أوافق على الاحتفاظ بالنسخة الأساسية مع النسخة التفاضلية','checkbox')],'اختياري: قاعدة البيانات والملفات الأخرى كاملة، والأصول المطابقة فقط يعاد استخدامها. يلزم تنزيل النسختين للاسترجاع؛ تحديثات النظام تستمر باستخدام نسخة كاملة.'),$form('التحقق من تحديث','update_verify',[$f('archive','Signed ZIP','file')],'حزم Ed25519 الموثوقة فقط. لا رفع .env أوstorage عبر التحديث.'),$form('تثبيت إصدار متحقق','update_install',[$f('id','Release UUID'),$f('confirm','أوافق على النسخ ووضع الصيانة قبل التحديث','checkbox'),$f('browser_fallback','تنفيذ متزامن من المتصفح فقط إذا تعذر Cron (قد تنتهي مهلة الطلب)','optional-checkbox')],'التنفيذ الافتراضي عبر Cron الحالي ويستمر بعد إغلاق المتصفح. عند الفشل راجع حالة التحديث ولا تعِد المحاولة تلقائيًا.')],
    12=>[$form('مسودة إشعار نظام','campaign',[$f('category','الفئة','select',['system','rewards','achievements','progress','account_security','support','promotion']),$f('ar_title','العنوان العربي'),$f('en_title','English title'),$f('ar_body','الرسالة العربية','textarea'),$f('en_body','English body','textarea'),$f('screen','الوجهة','select',['inbox','reward_claim_context','achievements','worlds_levels','my_account','help_support','missions_events']),$f('world_id','صورة العالم المنشور (اختياري، إلزامي للترويج)','select',[]),$f('wall_time','وقت محلي لكل لاعب؛ اختياري للإرسال الآن','datetime-local'),$f('expires_at','انتهاء الصلاحية UTC','datetime-local'),$f('user_ids','Player IDs بفاصلة؛ اختياري لكل المسجلين')],'الإشعار الترويجي يتطلب موافقة مستقلة من اللاعب وصورة عالم منشور؛ المالك فقط. حد2/24ساعة، صمت22–08، وتأخير6ساعات. قبول Firebase ليس إثبات الاستلام.'),$form('اعتماد وجدولة المسودة','campaign_schedule',[$f('id','Campaign UUID')]),$form('إلغاء الحملة قبل الإرسال','campaign_cancel',[$f('id','Campaign UUID')])],
    13=>[
        $form('Firebase HTTP v1 · Service Account','settings',[$f('kind','firebase','hidden'),$f('credentials','JSON سري','textarea')],'المشروع puzzlequest50sols. يُحفظ مشفرًا ولا يعرض بعد الحفظ. APNs وNative OAuth يحتاجان إعداد المنصات واختبار الأجهزة.',['android','ios']),
        $form('Google OAuth Audience','settings',[$f('kind','google','hidden'),$f('client_id','Web Client ID')],'مشروع الدخول مستقل عن Firebase. لا Client Secret لمسار Native ID Token.',['google']),
        $form('اعتماد صفحة قانونية','legal',[$f('slug','الصفحة','select',['privacy','terms','delete-account','help']),$f('locale','اللغة','select',['ar','en']),$f('version','رقم النسخة'),$f('body','النص الذي راجعه المختص','textarea'),$f('approved','راجعت واعتمدت هذا النص للنشر','checkbox')],'لا نصوص قانونية مصطنعة. النص يعرض محميًا دون HTML نشط.',['privacy']),
        $form('بوابة النشر القانونية','settings',[$f('kind','legal_gate','hidden'),$f('reviewed','الصفحات الأربع منشورة باللغتين والسياسة القانونية معتمدة','checkbox'),$f('delete_enabled','تفعيل طلب الحذف وفق سياسة30يوم استعادة ثم الحذف خلال30يوم أخرى','optional-checkbox')],'لا يتاح التفعيل قبل اعتماد الصفحات الثماني.',['privacy']),
        $form('SMTP والدعم','settings',[$f('kind','smtp','hidden'),$f('host','SMTP Host'),$f('port','Port','number'),$f('username','Username'),$f('password','Password','password'),$f('from','From address','email'),$f('scheme','Scheme','select',['smtp','smtps'])],'الدعم info@50sols.com. حفظ الإعدادات لا يثبت التسليم.',['privacy']),
        $form('حساب إدارة جديد','admin_create',[$f('name','الاسم'),$f('email','البريد','email'),$f('password','كلمة مرور12حرفًا على الأقل','password'),$f('role','الدور','select',['owner','content','support','analyst'])],'كل تغيير مسجل؛ لا حسابات افتراضية.',['security']),
        $form('PHP CLI للتحديث والفحص','settings',[$f('kind','php_cli','hidden'),$f('path','المسار الكامل لـPHP CLI')],'مثال /opt/cpanel/ea-php84/root/usr/bin/php. Cron يشغل artisan schedule:run كل دقيقة.',['hosting']),
        $form('المفتاح العام الموثوق للتحديثات','settings',[$f('kind','release_key','hidden'),$f('public_key','Ed25519 public key Base64')],'المفتاح الخاص يبقى خارج الخادم والـZIP.',['hosting']),
    ],
];
