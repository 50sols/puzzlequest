<!doctype html><html lang="ar" dir="rtl"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>استيراد عالم ومراحل بالجملة — PuzzleQuest</title>
<style>{!! file_get_contents(resource_path('css/admin.css')) !!}</style>
<link rel="stylesheet" href="{{ asset('world-bulk.css') }}?v={{ filemtime(public_path('world-bulk.css')) }}">
</head><body class="world-bulk"><main>
<header><a href="/admin/visual-studio?tab=worlds#worlds">← إدارة اللعبة المرئية</a>
<h1>📦 إنشاء أو تحديث عالم كامل — Bulk Import</h1>
<p>ارفع ZIP عالم كامل (world.json) أو ZIP مرحلة منفردة (level.json وmanifest.json). يكتشف النظام النوع تلقائيًا. حزمة المرحلة تُضاف كمسودة إلى العالم الموجود دون تغيير غلافه أو خلفيته. الاستيراد كمسودات هو الافتراضي. يمكن للمالك استيراد العالم ومراحله ونشرها دفعة واحدة بعد اعتماد QA وتأكيد الهوية.</p></header>
<section><h2>1. حمّل قالب ChatGPT المحفوظ</h2>
<p>زوّد ChatGPT بصور العالم والمراحل وحزم البازل الفعلية. الأسئلة والقالب محفوظان في الباك إند ويمكن تنزيلهما هنا.</p>
<p class="links"><a href="/admin/visual-studio/bulk/prompt">تعليمات وأسئلة ChatGPT</a>
<a href="/admin/visual-studio/bulk/template">JSON Template</a></p>
<pre>world.json
images/cover.png
images/background.png
images/level-001.png
puzzles/level-001-16.zip
puzzles/level-001-36.zip</pre>
<p>يجب أن تحتوي كل حزمة بازل فعلية على level.json وmanifest.json وmaster.png وقطع PNG وأقنعة SVG صحيحة.</p>
<p>يمكن استخدام ترتيب موجود في ZIP لعالم جديد: سيختار النظام أول ترتيب متاح تلقائيًا، ويعرض الرقم الفعلي في المعاينة، دون تغيير العوالم الحالية أو الملفات الأصلية.</p>
</section>
<section><h2>2. Verify &amp; Preview</h2>
<form id="bulk-form" enctype="multipart/form-data">@csrf
<label for="bulk-file">ارفع ZIP العالم أو المرحلة</label>
<input id="bulk-file" name="bundle" type="file" accept=".zip,application/zip" required>
<p class="muted">حتى 40 مرحلة و512MB للباكدج، وقد تتطلب استضافتك تعديل PHP upload_max_filesize وpost_max_size من cPanel. يُرفع الملف مرة واحدة عند المعاينة، ثم تُعالج كل مرحلة بطلب قصير قابل للاستكمال؛ لا تُعد تحميل الملف عند الاستيراد.</p>
<button type="button" id="bulk-preview">🔎 فحص ومعاينة</button>
<div id="bulk-result" role="status" aria-live="polite"></div>
<div id="bulk-approval" hidden>
<h2>3. استيراد العالم</h2>
<label for="bulk-world-confirm">اكتب ID العالم كما ظهر في نتيجة الفحص</label>
<input id="bulk-world-confirm" autocomplete="off" spellcheck="false">
<div id="bulk-existing-approval" hidden>
<p class="bulk-update-notice">⚠️ هذا العالم موجود بالفعل. سيتم استخدام World ID الثابت، والاحتفاظ بترتيب السيرفر إن اختلف عن ZIP، وتكييف أكواد مراحل البازل تلقائيًا. في حزمة المرحلة المنفردة يحتفظ النظام بصور العالم ويحدد المرحلة السابقة من قاعدة البيانات، ولا يستبدل مرحلة منشورة. في حزمة العالم يتم تحديث الصور والمراحل وإضافة الناقص دون حذف المراحل القديمة أو تغيير تقدم اللاعبين.</p>
<label class="consent"><input type="checkbox" id="bulk-update-confirm"> أوافق على تحديث العالم الموجود بالـZIP المحددة، مع الاحتفاظ بالإصدارات القديمة.</label>
</div>
<label class="consent"><input type="checkbox" id="bulk-draft-confirm"> أوافق على استيراد الحزم كمسودات دون نشرها أو منح مكافآت؛ سأجري QA قبل الاعتماد.</label>
<button type="button" id="bulk-import" disabled>📥 Import All as Drafts</button>
<div id="bulk-job-status" class="bulk-job-status" hidden role="status" aria-live="polite">
  <label for="bulk-progress">تقدم الاستيراد — يتم تجهيز المراحل واحدة تلو الأخرى</label>
  <progress id="bulk-progress" value="0" max="100"></progress>
  <strong id="bulk-progress-text">0%</strong>
  <p>في حال انقطاع الاتصال، يمكنك استكمال العملية دون إعادة رفع ZIP، ولن يتم نشر مراحل ناقصة.</p>
  <button type="button" id="bulk-resume" hidden>↻ فحص الحالة واستكمال الاستيراد</button>
</div>
@if($canPublish)
<div class="bulk-live-publish">
<h3>🚀 استيراد + تفعيل + نشر العالم بالكامل</h3>
<p>استيراد ونشر غلاف وخلفية العالم وصور مراحله، وتفعيل حزمة بازل واحدة من كل مرحلة. الحزم البديلة تبقى مسودات لأن التطبيق يدعم إصدار لعب نشطًا واحدًا للمرحلة.</p>
<label class="consent"><input type="checkbox" id="bulk-publish-qa"> أؤكد أنني اختبرت جميع المراحل والقطع والأقنعة والصور على جهاز فعلي وأوافق على نشرها.</label>
<label class="consent"><input type="checkbox" id="bulk-publish-confirm"> أوافق على نشر العالم الجديد ومراحله مباشرة للاعبين بعد نجاح الفحص.</label>
<p class="muted">للمالك فقط، مع تأكيد كلمة المرور خلال آخر 10 دقائق. يفحص السيرفر SHA-256 والقطع، ويحدّث فقط العالم المطابق في World ID، ويطابق كود كل مرحلة تلقائيًا مع ترتيب السيرفر؛ دون استبدال ملفات منشورة.</p>
<button type="button" id="bulk-publish" disabled>✅ استيراد واعتماد وتفعيل ونشر الكل بضغطة واحدة</button>
</div>
@endif
</div></form></section>
<footer>ZIP → Preview → QA → Import + Publish. لا تغيير للعوالم المنشورة أو أرصدة اللاعبين.</footer>
</main><script src="{{ asset('world-bulk.js') }}?v={{ filemtime(public_path('world-bulk.js')) }}" defer></script>
</body></html>