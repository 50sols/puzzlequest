<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{{ $title }} · PuzzleQuest</title><style>{!! file_get_contents(resource_path('css/admin.css')) !!}</style></head><body><aside><a class="brand" href="/admin">PuzzleQuest<span>لوحة التحكم</span></a><nav>@foreach($modules as $id=>$label)<a class="{{ $module===$id?'active':'' }}" href="/admin/module/{{ $id }}"><b>{{ str_pad($id,2,'0',STR_PAD_LEFT) }}</b>{{ $label }}</a>@endforeach</nav>@if(in_array($admin->role,['owner','content'],true))<a class="pill" href="/admin/visual-studio">🎨 إدارة اللعبة المرئية — العوالم والمراحل والقرى</a><a class="pill" href="/admin/catalog-visibility">المحتوى الظاهر في اللعبة · Catalog Visibility</a>@endif<a class="pill" href="/admin/world-categories">🗂️ إدارة تصنيفات العوالم وتحديث التطبيق</a><a class="pill" href="/admin/studio">ربط برنامج PuzzleQuest Studio</a><div class="aside-footer">{{ $admin->name }} · {{ $admin->role }}<form action="/admin/logout" method="post">@csrf<button class="secondary">تسجيل الخروج</button></form></div></aside><main class="workspace"><header><div><div class="eyebrow">PUZZLEQUEST / OPERATIONS</div><h1>{{ $title }}</h1></div><a class="pill" href="/health">حالة النظام</a></header>
@if(session('success'))<div class="notice success">{{ session('success') }}</div>@endif @if($errors->any())<div class="notice error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif @if(session('result'))<pre>{{ json_encode(session('result'),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre>@endif
@if(in_array($module,[2,3,7],true)&&in_array($admin->role,['owner','content'],true))<section><p><a class="pill" href="/admin/visual-studio">فتح المحرر المرئي الجديد: عوالم · مراحل · صور · قرى ومبانٍ</a></p></section>@endif
@if($module===3)<section><h2>Remote Content Studio</h2><p>أنشئ عوالم ومراحل، حمّل الصور، صمم القرية، وحرر المجموعات والفعاليات من برنامج Python. لا تُنشر المسودات تلقائيًا.</p><p><a class="pill" href="/admin/studio">تفعيل الاتصال وإدارة Tokens</a> <a class="pill" href="/api/v1/studio-content">معاينة المحتوى المنشور API</a></p>@if(isset($data['studio_counts']))<pre>{{ json_encode($data['studio_counts'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT) }}</pre>@endif</section>@endif
@if($module===13&&$admin->role==='owner')<section><h2>Performance Center · مركز الأداء</h2><a class="pill" href="/admin/performance-center">مراقبة الطلبات والتحكم في سياسة الأداء</a></section>@endif
@if($module===13)<section><div class="tabs">@foreach(['general'=>'عام','android'=>'Firebase Android','ios'=>'Firebase / APNs iOS','push'=>'سياسة Push','security'=>'الحسابات والأمان','privacy'=>'الخصوصية والدعم','hosting'=>'الاستضافة والمهام','google'=>'Google OAuth'] as $tab=>$label)<a class="pill" href="?tab={{ $tab }}">{{ $label }}</a>@endforeach</div><p>الأسرار لا تظهر بعد الحفظ؛ العميل والمزود يحتاجان اختبارًا فعليًا.</p>@if($data['tab']==='hosting')<pre>* * * * * /path/to/php /home/ACCOUNT/puzzlequest/artisan schedule:run &gt;&gt; /dev/null 2&gt;&amp;1</pre><p>Document Root هو public وحده. لا تعرض .env أوvendor أوstorage على الويب.</p>@endif @if($data['tab']==='push')<p>رسائل النظام فقط. حد2خلال24ساعة متحركة، صمت22–08محلي، ولاتزيد نافذة التأخير عن6ساعات. DST:أول تكرار UTC، والفجوة تنتقل لأول دقيقة محلية صالحة. Inbox مستقل عن وصول Push.</p>@endif</section>@endif
@if($module===14 && $admin->role==='owner')
<section>
<h2>⚔️ PuzzleQuest Friends Arena</h2>
<p>حالة النظام الاجتماعي: <strong>{{ $data['arena_enabled'] ? 'مفعّل' : 'موقوف' }}</strong>.
يجب أن تكون الحسابات مؤكدة البريد؛ الطلبات والحظر ونتائج التحديات محمية من السيرفر.</p>
<div class="cards">@foreach(($data['arena_metrics']??[]) as $name=>$value)
<article><small>{{ $name }}</small><strong>{{ number_format($value) }}</strong></article>
@endforeach</div>
<form method="post" action="/admin/module/14">@csrf
<input type="hidden" name="action" value="arena_policy">
<label>التحكم في إنشاء الصداقات والتحديات
<select name="enabled"><option value="1" @selected($data['arena_enabled'])>مفعّل</option>
<option value="0" @selected(!$data['arena_enabled'])>إيقاف فوري للطلبات والتحديات الجديدة</option></select></label>
<p>الإيقاف لا يمحو العلاقات أو التاريخ. يلزم تأكيد هوية مالك النظام.</p>
<button type="submit">حفظ حالة Friends Arena</button></form>
<hr>
<h3>إلغاء تحدٍ مسيء لم يكتمل</h3>
<form method="post" action="/admin/module/14">@csrf
<input type="hidden" name="action" value="arena_cancel">
<label>Challenge UUID <input dir="ltr" name="id" maxlength="36" required></label>
<label class="check"><input type="checkbox" name="confirm" value="1" required>أؤكد مراجعة التحدي قبل إلغائه</label>
<button type="submit">إلغاء التحدي</button></form>
<p>Live وAsync لا يمنحان العملات أو يفتحان مراحل؛ الفائز يحسب من نتيجة محاولة البازل الموثقة لكل لاعب.</p>
</section>
@endif
@if($module===9 && $admin->role==='owner')
<section><h2>🎯 AdMob — الإعلانات والتوزيع الذكي</h2>
<p>Android Production App ID (ثابت وقت بناء APK، وليس Ad Unit ID): <code>{{ $data['ad_android_app_id'] }}</code></p>
<p>تظهر في نسخة QA وحدات Google التجريبية فقط؛ حفظ معرّفات الإنتاج هنا لا يفعّل تحصيل إيرادات أو إعلانات مدفوعة تلقائيًا. يجب تهيئة إصدار الإنتاج واعتماد الخصوصية والتحقق من SSV أولًا. اضبط Rewarded Ad Unit بمكافأة item=puzzle_reward وamount=1، ثم اربط Google SSV بـ /api/v1/ads/ssv.</p>
<form method="post" action="/admin/module/9">@csrf
<input type="hidden" name="action" value="ad_policy">
@php($ad=$data['ad_configuration'])
<div class="form-grid">
@foreach(['banner_enabled'=>'إظهار Banner في التصفح فقط','interstitial_enabled'=>'Interstitial بعد إتمام المراحل','rewarded_enabled'=>'Rewarded اختياري للتلميحات والصورة'] as $field=>$label)
<label class="check"><input type="checkbox" name="{{ $field }}" value="1" @checked($ad[$field])>{{ $label }}</label>
@endforeach
@foreach(['min_minutes'=>'أقل عدد دقائق بين Interstitial (6–60)','min_levels'=>'أقل عدد مراحل مكتملة بين إعلانين (2–20)','max_30min'=>'أقصى إعلانات في 30 دقيقة (1–4)','max_session'=>'أقصى إعلانات في الجلسة (1–10)','max_utc_day'=>'أقصى إعلانات في اليوم UTC (1–24)'] as $field=>$label)
<label>{{ $label }}<input name="{{ $field }}" type="number" min="1" max="60" value="{{ $ad[$field] }}" required></label>
@endforeach
@foreach(['android_banner'=>'Android Banner','android_interstitial'=>'Android Interstitial','android_rewarded'=>'Android Rewarded (SSV)','ios_banner'=>'iOS Banner','ios_interstitial'=>'iOS Interstitial','ios_rewarded'=>'iOS Rewarded (SSV)'] as $field=>$label)
<label>{{ $label }}<input dir="ltr" name="{{ $field }}" value="{{ $ad['units'][$field]??'' }}" placeholder="ca-app-pub-XXXXXXXXXXXXXXXX/YYYYYYYYYY" maxlength="80" autocomplete="off"></label>
@endforeach
</div><p>إعلانات الإنتاج متوقفة افتراضيًا حتى اكتمال موافقة النشر. مطلوب تأكيد هوية المالك قبل الحفظ. لا تضع App ID الذي يحتوي على ~ في خانة وحدة إعلانية تحتوي على /.</p>
<button>حفظ سياسة الإعلانات ووحدات الإنتاج (يعطل التشغيل حتى إعادة الاعتماد)</button>
</form>
<hr>
<p>حالة إعلانات الإنتاج: <strong>{{ $ad['production_live']?'مفعّلة':'متوقفة' }}</strong>. تفعيل الإعلانات لا يعني أن Google وافقت على التطبيق أو أن SSV اختُبر فعليًا. لا تفعلها إلا بعد ضبط وحدات AdMob، إعداد GDPR/UMP، وربط Rewarded SSV بالمكافأة item=puzzle_reward وamount=1 واختبار إشعار فعلي.</p>
<form method="post" action="/admin/module/9">@csrf
<input type="hidden" name="action" value="ad_live">
<label>الإجراء <select name="live" required><option value="0">إيقاف الإعلانات فورًا</option><option value="1">اعتماد وتفعيل إعلانات Production</option></select></label>
<label class="check"><input type="checkbox" name="privacy_confirmed" value="1">راجعت رسالة موافقة UMP والخصوصية والجمهور المستهدف 13+</label>
<label class="check"><input type="checkbox" name="ssv_confirmed" value="1">تحققت من إعداد Google AdMob SSV وربط الوحدة الفعلية وتحقق المكافأة</label>
<label class="check"><input type="checkbox" name="confirm" value="1" required>أؤكد تنفيذ الإجراء بصفتي مالك النظام وبعد إعادة المصادقة</label>
<button>تطبيق قرار تشغيل/إيقاف إعلانات Production</button>
</form></section>
@endif
@if($module===9 && $admin->role==='owner')
<section>
<h2>📄 app-ads.txt — البائعون المعتمدون للإعلانات</h2>
<p>الرابط العام: <a href="/app-ads.txt" target="_blank" rel="noopener" dir="ltr">/app-ads.txt</a>. يجب أن يتطابق نطاق Developer website في Google Play مع النطاق الذي ينشر الملف. يظهر السطر الأساسي تلقائيًا من AdMob App ID الحقيقي للمشروع، ويمكنك إضافة سطور موثوقة للشبكات الأخرى.</p>
<form method="post" action="/admin/module/9">@csrf
<input type="hidden" name="action" value="app_ads_txt">
<label>محتوى app-ads.txt<textarea dir="ltr" name="app_ads_txt" rows="7" maxlength="8192" required spellcheck="false">{{ old('app_ads_txt', $data['app_ads_txt']??'') }}</textarea></label>
<p>الصيغة: google.com, pub-XXXXXXXXXXXXXXXX, DIRECT, f08c47fec0942fa0. لا تستخدم Google test publisher، ولا تضف شبكة أخرى دون الحصول على سطرها المعتمد منها.</p>
<button type="submit">تحقق واحفظ app-ads.txt</button></form>
</section>
@endif
@if($module===12&&$admin->role==='owner')
<section><h2>📲 تجربة إرسال Push لمستخدم محدد</h2>
<p>تظهر جميع حسابات اللاعبين النشطة، بما فيها الضيوف. اللاعب الجاهز فقط يمكن اختياره للإرسال؛ البقية يظهر سبب عدم جاهزيتهم. قبول Firebase لا يثبت وصول الرسالة للهاتف، ويتطلب الإرسال تأكيد هوية المالك.</p><p>نتائج البحث: {{ ($data['push_test_users']??collect())->count() }} · الجاهزون: {{ $data['push_test_ready']??0 }}. البحث بالاسم أو البريد أو رقم اللاعب، وآخر 150 نتيجة كحد أقصى.</p>
<form method="get" action="/admin/module/12" class="inline"><label>البحث عن مستخدم بالاسم أو البريد<input name="user_q" value="{{ $data['push_test_query']??'' }}" maxlength="100" placeholder="اسم اللاعب أو بريده"></label><button type="submit" class="secondary">🔎 بحث</button></form>
<form method="post" action="/admin/push-test">@csrf
<div class="form-grid"><label>المستخدم المستهدف<select name="user_id" required><option value="">اختر اللاعب</option>@foreach(($data['push_test_users']??[]) as $user)<option value="{{ $user->id }}" @disabled(!$user->push_ready)>{{ $user->is_guest?'ضيف / Guest':$user->name }} (#{{ $user->id }}){{ $user->email?' — '.$user->email:'' }} — {{ $user->push_status }}</option>@endforeach</select></label>
<label>عنوان الإشعار<input name="title" value="PuzzleQuest — Test Push" maxlength="100" required></label>
<label>نص رسالة Push<textarea name="body" maxlength="300" required placeholder="رسالة تجريبية للتحقق من وصول إشعارات PuzzleQuest."></textarea></label>
<label>صورة عالم مع الإشعار (اختياري)<select name="world_id"><option value="">بدون صورة</option>@foreach(($data['promotion_worlds']??[]) as $world)<option value="{{ $world['id'] }}">{{ $world['title']['ar'] }} — {{ $world['title']['en'] }}</option>@endforeach</select></label></div>
<label class="check"><input type="checkbox" name="confirmed" value="1" required> أوافق على إرسال الإشعار إلى مستخدم واحد فقط.</label>
<button type="submit">📲 إرسال Test Push</button>
</form><p>يشترط تفعيل اللاعب لموافقة Push وتوافر جهاز مسجل؛ حد الاختبارات 5 يوميًا، ولا تظهر رموز Firebase. لا تخلط بين قبول Firebase ووصول الإشعار للجهاز.</p>
<h3>سجل آخر اختبارات Push — للمشرف العام فقط</h3>
<div class="table-wrap"><table><thead><tr><th>الوقت</th><th>اللاعب</th><th>الجهاز</th><th>قبول Firebase</th><th>HTTP</th><th>مرجع الرسالة</th><th>الاستلام</th></tr></thead><tbody>
@forelse(($data['push_test_history']??[]) as $record)
<tr>
<td>{{ $record->created_at }}</td>
<td>#{{ $record->subject }}</td>
<td>{{ $record->details['device_platform']??'—' }}</td>
<td>{{ ($record->details['provider_accepted']??false)?'مقبول':'مرفوض' }}</td>
<td>{{ $record->details['provider_http']??'—' }}</td>
<td><code>{{ $record->details['provider_message_id']??($record->details['provider_error']??'—') }}</code></td>
<td>غير مؤكد — تحقق من الهاتف</td>
</tr>
@empty<tr><td colspan="7">لا توجد اختبارات مسجلة حتى الآن.</td></tr>@endforelse
</tbody></table></div>
</section>
@endif
@if($module===12 && count($data['promotion_worlds']??[])>0)
<section><h3>🖼️ معاينة صور العوالم المتاحة للإشعارات</h3>
<div class="cards">@foreach($data['promotion_worlds'] as $world)
<article><img src="{{ $world['image_url'] }}" alt="{{ $world['title']['ar'] }}" loading="lazy"
 style="max-width:100%;height:110px;object-fit:cover;border-radius:8px">
<strong>{{ $world['title']['ar'] }}</strong><small>{{ $world['id'] }}</small></article>
@endforeach</div><p>تُعرض صور أغلفة العوالم المنشورة فقط، وتُرفق عند اختيار العالم من جدول الإشعارات أو الإرسال التجريبي.</p></section>
@endif
@if($module===6)<section><form method="get"><label>بحث بالبريد أو الاسم<input name="q" value="{{ request('q') }}"></label><button class="secondary">بحث</button></form></section>@endif
@if(isset($data['metrics']))<div class="cards">@foreach($data['metrics'] as $label=>$value)<article><small>{{ $label }}</small><strong>{{ number_format($value) }}</strong></article>@endforeach</div>@endif
@if(isset($data['ticket'])&&$data['ticket'])<section><h2>{{ $data['ticket']->title }}</h2><p class="multiline">{{ $data['ticket']->description }}</p>@if($data['ticket']->image_path)<a href="/admin/support/{{ $data['ticket']->id }}/image">عرض الصورة الخاصة</a>@endif @foreach($data['replies'] as $reply)<blockquote>{{ $reply->body }}</blockquote>@endforeach<nav class="tabs" aria-label="{{ request('lang')==='en'?'Reply pages':'صفحات الردود' }}">@if($data['replies']->previousPageUrl())<a class="pill" href="{{ $data['replies']->previousPageUrl() }}">{{ request('lang')==='en'?'Previous replies':'الردود السابقة' }}</a>@endif @if($data['replies']->nextPageUrl())<a class="pill" href="{{ $data['replies']->nextPageUrl() }}">{{ request('lang')==='en'?'Next replies':'الردود التالية' }}</a>@endif</nav></section>@endif
@if($module===11&&isset($data['records']))
<details class="release-history"><summary>📦 سجل الإصدارات والتحديثات ({{ count($data['records']) }}) — اضغط للفتح</summary>
<section><h2>تاريخ الإصدارات</h2><p><a class="pill" href="/admin/system-update-status">متابعة حالة التحديث / Scheduler</a></p><p>قد يستمر التحديث بعد انتهاء مهلة المتصفح. لا تعِد رفع الحزمة أو تلغِ الصيانة أثناء النسخ أو التثبيت. راجع حالة الإصدار بعد عودة الموقع.</p><div class="table-wrap"><table><thead><tr><th>الإصدار</th><th>الحالة</th><th>التاريخ</th><th>معرف التحديث</th></tr></thead><tbody>
@forelse($data['records'] as $release)<tr><td>{{ $release->version }}</td><td>{{ $release->state }}</td><td>{{ $release->created_at }}</td><td>{{ $release->id }}</td></tr>@empty<tr><td colspan="4">لا توجد إصدارات مسجلة</td></tr>@endforelse
</tbody></table></div></section></details>
@endif
@if(isset($data['backup_inventory']))<section><h2>إدارة مساحة النسخ الاحتياطية</h2><p>{{ $data['backup_inventory']['count'] }} نسخة · {{ number_format($data['backup_inventory']['bytes']/1073741824,2) }} GiB · {{ $data['backup_inventory']['eligible_count'] }} مؤهلة للمراجعة ({{ number_format($data['backup_inventory']['eligible_bytes']/1073741824,2) }} GiB). ملفات جزئية: {{ $data['backup_inventory']['partial_count'] }}.</p>@if($data['backup_inventory']['dependency_unknown'])<div class="notice error">بيانات ارتباط نسخة تفاضلية غير متاحة. تم منع حذف جميع النسخ لحماية الاسترجاع.</div>@endif<p>الاحتفاظ بآخر 7 نسخ على الأقل، وكل نسخة مرتبطة بإصدار، وأي نسخة عمرها أقل من 90 يومًا. لا يوجد حذف تلقائي. حذف نسخة مؤهلة أو ملف مؤقت متروك يحتاج تأكيد الهوية وموافقة صريحة.</p><div class="table-wrap"><table><thead><tr><th>النسخة</th><th>MB</th><th>الحماية</th><th>الإجراء</th></tr></thead><tbody>@foreach(array_slice($data['backup_inventory']['entries'],0,100) as $entry)<tr><td>{{ basename($entry['path']) }} @if($entry['kind']==='incremental_content')<small>تفاضلية — الأساس: {{ $entry['base']??'غير متاح؛ لا تحذف أي نسخة' }}</small>@endif</td><td>{{ number_format($entry['bytes']/1048576,1) }}</td><td>{{ ['release_reference'=>'مرتبطة بإصدار','recent_reserve'=>'احتياطي حديث','retention_period'=>'ضمن مدة الاحتفاظ','eligible_review'=>'مؤهلة للمراجعة'][$entry['reason']] }}</td><td>@if($entry['eligible'])<form method="post">@csrf<input type="hidden" name="action" value="backup_prune"><input type="hidden" name="name" value="{{ basename($entry['path']) }}"><label><input type="checkbox" name="confirm" value="1" required> تأكيد حذف هذه النسخة</label><button>حذف النسخة المحددة</button></form>@endif</td></tr>@endforeach</tbody></table></div>
@if(count($data['backup_inventory']['partial_entries']??[]))
<h3>ملفات مؤقتة متروكة</h3><p>فقط ملفات النسخ المؤقتة المعروفة الأقدم من 24 ساعة، بعد انتهاء جميع عمليات التحديث والاسترجاع. لا يتضمن ذلك النسخ المنشورة.</p>
<div class="table-wrap"><table><thead><tr><th>الملف</th><th>MB</th><th>الإجراء</th></tr></thead><tbody>@foreach($data['backup_inventory']['partial_entries'] as $entry)<tr><td>{{ $entry['name'] }}</td><td>{{ number_format($entry['bytes']/1048576,1) }}</td><td>@if($entry['eligible'])<form method="post">@csrf<input type="hidden" name="action" value="backup_prune_partial"><input type="hidden" name="name" value="{{ $entry['name'] }}"><label><input type="checkbox" name="confirm" value="1" required> تأكيد حذف الملف المؤقت</label><button>تنظيف الملف المحدد</button></form>@else حديث — محمي@endif</td></tr>@endforeach</tbody></table></div>@endif
</section>@endif
@if(isset($data['backups']))<section><h2>الإصدار {{ $data['version'] }}</h2><ul>@foreach($data['backups'] as $backup)<li><a href="/admin/backups/{{ basename($backup) }}">{{ basename($backup) }}</a></li>@endforeach</ul><p>تعرض أحدث 30 نسخة فقط، دون حذف أي نسخة. النسخ مشفرة. استعادة البيانات تحتاج APP_KEY الأصلي؛ لا تفترض أن Migration قابلة للعكس.</p></section>@endif
<div class="form-cards">@foreach($forms as $form)@if(!$form['tabs']||in_array($data['tab']??'',$form['tabs'],true))<section><h2>{{ $form['title'] }}</h2><p>{{ $form['note'] }}</p><form method="post" enctype="multipart/form-data">@csrf<input type="hidden" name="action" value="{{ $form['action'] }}"><div class="form-grid">@foreach($form['fields'] as $field)@php($bannerDefaults=['enabled'=>'0','emergency_stop'=>'1','policy_approved'=>'0','child_directed'=>'1'])@php($bannerRaw=$data['banner_config'][$field['name']]??$bannerDefaults[$field['name']]??'')@php($bannerValue=$module===9&&$form['action']==='banner_ads'?old($field['name'],(string)(is_bool($bannerRaw)?(int)$bannerRaw:$bannerRaw)):null)@php($optional=in_array($field['name'],['wall_time','user_ids','world_id','android_unit','ios_unit'],true)||$field['type']==='optional-checkbox')
@if($field['type']==='hidden')<input type="hidden" name="{{ $field['name'] }}" value="{{ $field['label'] }}">@elseif(in_array($field['type'],['checkbox','optional-checkbox'],true))<label class="check"><input type="checkbox" name="{{ $field['name'] }}" value="1" @required(!$optional)>{{ $field['label'] }}</label>@else<label>{{ $field['label'] }}@if($field['type']==='textarea')<textarea name="{{ $field['name'] }}" @required(!$optional)></textarea>@elseif($field['type']==='select')<select name="{{ $field['name'] }}">@foreach($field['options'] as $key=>$value)<option value="{{ is_array($value)?$value['value']:(is_int($key)?$value:$key) }}" @selected($bannerValue!==null&&(string)$bannerValue===(string)(is_array($value)?$value['value']:(is_int($key)?$value:$key)))>{{ is_array($value)?$value['label']:$value }}</option>@endforeach</select>@else<input type="{{ $field['type'] }}" name="{{ $field['name'] }}" value="{{ !in_array($field['type'],['password','file'],true)&&$field['name']==='id'?request('id'):'' }}" @required(!$optional) @if($field['type']==='password') autocomplete="new-password" @endif>@endif</label>@endif @endforeach</div><button>تنفيذ وحفظ</button></form></section>@endif @endforeach</div>
@foreach($data as $key=>$value)@if(!in_array($key,['metrics','ticket','replies','version','backups','backup_inventory','tab','push_test_users','push_test_query'],true)&&!($module===11&&$key==='records')&&is_iterable($value)&&count($value))<section><h2>{{ $key }}</h2>@php($first=($value instanceof \Illuminate\Pagination\CursorPaginator||$value instanceof \Illuminate\Pagination\Paginator)?collect($value->items())->first():collect($value)->first())@if($key==='records'&&is_object($first))<div class="table-wrap"><table><thead><tr>@foreach(array_keys((array)$first) as $column)<th>{{ $column }}</th>@endforeach<th></th></tr></thead><tbody>@foreach($value as $row)<tr>@foreach((array)$row as $cell)<td>{{ is_scalar($cell)?$cell:json_encode($cell,JSON_UNESCAPED_UNICODE) }}</td>@endforeach<td>@if(isset($row->id)&&in_array($module,[3,6,10]))<a href="{{ request()->fullUrlWithQuery(['id'=>$row->id,'reply_page'=>null]) }}">{{ request('lang')==='en'?'Details':'تفاصيل' }}</a>@endif</td></tr>@endforeach</tbody></table></div>@else<pre>{{ json_encode($value,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) }}</pre>@endif</section>@endif @if($key==='records'&&($value instanceof \Illuminate\Pagination\CursorPaginator||$value instanceof \Illuminate\Pagination\Paginator))<nav class="tabs" aria-label="{{ request('lang')==='en'?'Record pages':'صفحات السجلات' }}">@if($value->previousPageUrl())<a class="pill" href="{{ $value->previousPageUrl() }}">{{ request('lang')==='en'?'Previous':'السابق' }}</a>@endif @if($value->nextPageUrl())<a class="pill" href="{{ $value->nextPageUrl() }}">{{ request('lang')==='en'?'Next':'التالي' }}</a>@endif</nav>@endif @endforeach
<details><summary>تأكيد الهوية للعمليات الحساسة</summary><form class="inline" method="post" action="/admin/reauth">@csrf<label>كلمة المرور<input type="password" name="password" autocomplete="current-password" required></label><button class="secondary">تأكيد الهوية</button></form></details><footer>بيانات فعلية من قاعدة البيانات · كل التغييرات مسجلة · {{ now()->utc()->format('Y-m-d H:i') }} UTC</footer></main></body></html>
