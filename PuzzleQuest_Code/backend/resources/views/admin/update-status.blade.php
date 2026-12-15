<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>System update status · PuzzleQuest</title><style>{!! file_get_contents(resource_path('css/admin.css')) !!}</style></head><body><main class="workspace"><h1>حالة تحديث النظام</h1><div class="cards"><article><small>الإصدار الحالي</small><strong>{{ $version }}</strong></article><article><small>Scheduler</small><strong>{{ $scheduler?'نشط':'لم يتم تأكيده' }}</strong></article><article><small>قفل التنفيذ</small><strong>{{ $busy===null?'غير معروف':($busy?'مشغول':'متاح') }}</strong></article><article><small>الصيانة</small><strong>{{ $maintenance?'نشطة':'متوقفة' }}</strong></article></div>
<section>@if(session('success'))<div class="notice">{{ session('success') }}</div>@endif @if($errors->any())<div class="notice error">{{ $errors->first() }}</div>@endif
@foreach($recovery_options as $id=>$action)
<form method="post" action="/admin/system-update-recovery">@csrf
<input type="hidden" name="id" value="{{ $id }}"><input type="hidden" name="action" value="{{ $action }}">
<p>{{ match($action){'cancel_pre_apply'=>'ثبت السجل أن التطبيق لم يبدأ. يمكنك إلغاء التحديث المنقطع وإعادة فتح الموقع.','resume'=>'تم حفظ مرحلة يمكن استئنافها بأمان. سيعمل المجدول بعد تأكيد المالك؛ لن يعيد ترحيلًا غير مؤكد.','resume_browser'=>'المجدول غير مؤكد. استئناف يدوي من المتصفح بعد مراجعة المرحلة؛ قد تنتهي مهلة الطلب، ولن يعيد النظام ترحيلًا غير مؤكد.','cancel_unstarted'=>'التحديث لم يبدأ التطبيق. يمكنك إلغاء العملية غير المبدوءة وإعادة التحقق من الحزمة.',default=>'اكتمل التطبيق والترحيل؛ يمكن التحقق من الملفات وإنهاء الصيانة.'} }}</p>
<label><input type="checkbox" name="confirm" value="1" required> أؤكد مراجعة حالة التحديث وعدم وجود عملية أخرى.</label>
<label>كلمة مرور المالك<input name="password" type="password" autocomplete="current-password" required></label>
<button type="submit">تنفيذ الاسترجاع الآمن / Safe recovery</button></form>
@endforeach
@foreach($recovery_evidence??[] as $id=>$evidence)
<article><h3>مرحلة التحديث: {{ $evidence['phase'] }}</h3>
@if($evidence['isolated_required']&&$busy===false)<div class="notice error">انقطع ترحيل قاعدة البيانات قبل تسجيل اكتماله. قد تكون بعض أوامر DDL قد نُفذت بالفعل. لا يُعاد الترحيل ولا تُرفع الصيانة تلقائيًا. استرجع النسخة الموثقة إلى بيئة منفصلة، وراجع المخطط والبيانات قبل أي استعادة حية.</div>@elseif($evidence['isolated_required'])<p>مرحلة ترحيل قاعدة البيانات جارية أو تعذر تأكيد حالة القفل. لا تتدخل حتى يتأكد توقف العملية.</p>@endif
@if($evidence['backup'])<p>النسخة المرتبطة: {{ $evidence['backup'] }} — SHA-256: <code>{{ $evidence['sha256'] }}</code></p>
@if($busy===false)<form method="post" action="/admin/system-update-backup/{{ $id }}">@csrf
<label><input type="checkbox" name="confirm" value="1" required> تنزيل مشفر للاسترجاع المعزول فقط</label>
<label>كلمة مرور المالك<input name="password" type="password" autocomplete="current-password" required></label>
<button type="submit">التحقق وتنزيل نسخة الاسترجاع / Verify &amp; download</button></form>@endif
@else<p>لا توجد نسخة موثقة متاحة من هذا السجل. أبقِ الصيانة نشطة وراجع الملفات من cPanel.</p>@endif
</article>@endforeach
<p>الحالات: queued = في انتظار Cron، backing_up = النسخ، installing = تطبيق الملفات والترحيل، installed = تم، recovery_required = يحتاج استرجاع. لا تحاول التثبيت مرة أخرى أثناء العمل.</p>@if($records->contains(fn($r)=>in_array($r->state,['backing_up','installing'],true))&&$busy===false)<div class="notice error">قد تكون العملية انقطعت. لا تلغ الصيانة أو تعيد التحديث قبل التحقق من النسخة الاحتياطية والملفات.</div>@endif
<table><thead><tr><th>الإصدار</th><th>الحالة</th><th>آخر تغيير</th><th>النسخة الاحتياطية</th></tr></thead><tbody>@foreach($records as $r)<tr><td>{{ $r->version }}</td><td>{{ $r->state }} @if($r->error)<small>{{ $r->error }}</small>@endif</td><td>{{ $r->updated_at }}</td><td>{{ $r->backup_path?basename($r->backup_path):'—' }}</td></tr>@endforeach</tbody></table><p><a class="pill" href="/admin/system-update-status">تحديث الحالة</a> <a class="pill" href="/admin/module/11">العودة للتحديثات</a></p></section></main></body></html>