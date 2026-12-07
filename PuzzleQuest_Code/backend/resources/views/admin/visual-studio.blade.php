<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>إدارة اللعبة المرئية · PuzzleQuest</title>
<style>{!! file_get_contents(resource_path('css/admin.css')) !!}</style>
<link rel="stylesheet" href="{{ asset('visual-studio.css') }}?v={{ filemtime(public_path('visual-studio.css')) }}">
</head>
<body class="visual-studio">
<aside>
  <a class="brand" href="/admin">PuzzleQuest<span>لوحة التحكم</span></a>
  <nav>
    <a href="/admin">نظرة عامة</a>
    <a class="active" href="/admin/visual-studio">🎨 إدارة اللعبة المرئية</a>
    <a href="/admin/visual-studio/bulk">📦 Bulk Import — ChatGPT</a>
    <a href="/admin/module/2">العوالم والمراحل القديمة</a>
    <a href="/admin/module/3">حزم المراحل</a>
    <a href="/admin/module/7">اقتصاد المباني</a>
    <a href="/admin/module/11">النسخ والتحديثات</a>
  </nav>
  <p>أي حفظ هنا ينشئ مسودة. النشر إجراء منفصل ومحمي.</p>
  <div class="aside-footer"><a href="/admin/studio">ربط برنامج Studio</a></div>
</aside>
<main class="workspace">
<header class="vs-header"><div><div class="eyebrow">PUZZLEQUEST / VISUAL CONTENT STUDIO</div>
<h1>إدارة اللعبة المرئية</h1><p><a class="pill" href="/admin/visual-studio/bulk">📦 استيراد عالم كامل من ChatGPT</a></p><p>نظّم العوالم والمراحل والأصول ومشاهد القرى بدون كتابة JSON.</p></div>
<a class="pill" href="/admin">رجوع للوحة</a></header>
@if(session('success'))<div class="notice success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="notice error" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<div class="vs-summary">
  <article><small>العوالم</small><strong>{{ count($worlds) }}</strong></article>
  <article><small>المراحل</small><strong>{{ count($levels) }}</strong></article>
  <article><small>الصور المرفوعة</small><strong>{{ count($media) }}</strong></article>
  <article><small>مشاهد القرى</small><strong>{{ count(array_filter($documents,fn($d)=>$d['kind']==='village_scene')) }}</strong></article>
</div>
<div class="vs-tabs" role="tablist" aria-label="أقسام إدارة محتوى اللعبة">
  <button type="button" class="vs-tab is-active" data-tab="worlds">🌍 العوالم</button>
  <button type="button" class="vs-tab" data-tab="levels">🧩 المراحل</button>
  <button type="button" class="vs-tab" data-tab="assets">🖼️ مكتبة الصور</button>
  <button type="button" class="vs-tab" data-tab="villages">🏘️ القرى والمباني</button>
  <button type="button" class="vs-tab" data-tab="publish">✅ المعاينة والنشر</button>
</div>
<div class="vs-level-world-toolbar">
  <label for="level-world-filter">🌍 عالم المراحل</label>
  <select id="level-world-filter" aria-label="اختيار العالم الذي يحتوي المراحل"></select>
  <span class="vs-hint" id="level-world-summary">اختر العالم لعرض مراحله ورفع حزمها.</span>
</div>

<div class="vs-pane is-active" id="pane-worlds">
  @if($canReorderWorlds)
  <section class="vs-published-order">
    <div class="vs-order-heading"><div>
      <h2>↕️ ترتيب العوالم المنشورة — سحب وإفلات</h2>
      <p>اسحب العالم لمكانه الجديد ثم اضغط «حفظ الترتيب». يمكنك أيضًا استخدام السهمين من الهاتف أو لوحة المفاتيح.</p>
      <p class="vs-hint">هذا يغيّر ترتيب ظهور العوالم في التطبيق فقط؛ لا يغيّر World ID أو كود مراحل البازل أو تقدم اللاعبين.</p>
    </div></div>
    <ol id="world-order-list" class="vs-order-list" aria-label="العوالم المنشورة حسب ترتيب ظهورها"></ol>
    <div class="vs-order-actions">
      <button type="button" id="world-order-save" disabled>💾 حفظ الترتيب في اللعبة</button>
      <button type="button" class="secondary" id="world-order-reset" disabled>إلغاء التغييرات</button>
      <span id="world-order-status" role="status" aria-live="polite"></span>
    </div>
    <details><summary>تأكيد هوية المالك إذا انتهت صلاحيتها</summary>
      <form method="post" action="/admin/reauth" class="inline">
        @csrf<label>كلمة المرور<input type="password" name="password" autocomplete="current-password" required></label>
        <button type="submit" class="secondary">تأكيد الهوية</button>
      </form>
    </details>
  </section>
  @endif
  <div class="vs-split">
    <section><h2>قائمة العوالم</h2><p>اختر عالمًا لعرض وتعديل عنوانه أو إضافة عالم جديد.</p>
      <div class="vs-card-list" id="world-list"></div>
      <button type="button" class="secondary" id="new-world">+ عالم جديد</button>
    </section>
    <section><h2>بيانات العالم</h2>
      <form method="post" action="/admin/visual-studio" id="world-form">
        @csrf<input type="hidden" name="action" value="world_save">
        <label>معرّف العالم (English snake_case)<input name="id" id="world-id" pattern="[a-z0-9_]{3,80}" maxlength="80" required placeholder="magic_forest"></label>
        <div class="form-grid"><label>الاسم بالعربية<input name="title_ar" id="world-ar" maxlength="120" required></label>
          <label>English name<input name="title_en" id="world-en" maxlength="120" required></label></div>
        <label>رقم العالم الأصلي (خاص بأكواد المراحل، ولا يتغير بالسحب)<input name="position" id="world-position" type="number" min="1" max="100000" value="4" required></label>
        <p class="vs-hint">احفظ بيانات العالم أولًا، ثم أدخل المرحلة الأولى وصور الغلاف والخلفية، واعتمد فتح العالم من نفس الصفحة. لن يبدأ اللعب قبل نشر حزمة بازل صالحة.</p>
        <button>حفظ اسم العالم</button>
      </form>
      <form method="post" action="/admin/visual-studio" id="world-visibility-form"
        data-confirm="تغيير حالة العالم سيؤثر على ظهور مراحله للاعبين. هل تمت مراجعة المحتوى؟">
        @csrf<input type="hidden" name="action" value="world_visibility">
        <input type="hidden" name="id" id="visibility-world-id">
        <label>حالة العالم<select name="published" id="visibility-world-status">
          <option value="0">مغلق / غير منشور</option><option value="1">منشور</option>
        </select></label>
        <label class="check"><input type="checkbox" name="content_qa_approved" value="1" required> تمت مراجعة أثر التغيير على اللاعبين</label>
        <button class="secondary">تطبيق حالة العالم</button>
      </form>
    </section>
  </div>
  <section class="vs-world-first-stage" id="world-starter-panel">
    <h2>المرحلة الأولى — الاسم والكود</h2>
    <p>أدخل مرحلة أولى واحدة على الأقل حتى يمكن اعتماد ظهور العالم في الـAPK. هذه البيانات لا تفتح اللعب قبل رفع حزمة البازل ونشرها من «المراحل».</p>
    <form method="post" action="/admin/visual-studio" id="world-first-level-form">
      @csrf<input type="hidden" name="action" value="world_first_level_save">
      <input type="hidden" name="world_id" id="starter-world-id">
      <input type="hidden" name="position" value="1">
      <div class="form-grid">
        <label>معرّف المرحلة الأولى<input name="id" id="starter-level-id"
          pattern="[a-z0-9_]{3,100}" maxlength="100" placeholder="level_001_snow_land" required></label>
        <label>كود العرض<input name="display_code" id="starter-level-code"
          pattern="[0-9]+-[0-9]+" placeholder="2-1" required></label>
        <label>اسم المرحلة بالعربية<input name="title_ar" id="starter-level-ar" minlength="2" maxlength="120" required></label>
        <label>English level name<input name="title_en" id="starter-level-en" minlength="2" maxlength="120" required></label>
      </div>
      <p id="world-starter-state" class="vs-hint" role="status">اختر عالمًا محفوظًا لتسجيل أول مرحلة.</p>
      <button type="submit" id="world-starter-save">حفظ المرحلة الأولى</button>
      <a id="world-add-levels-link" href="/admin/visual-studio?tab=levels#levels">إضافة باقي المراحل وحزم البازل من صفحة المراحل</a>
    </form>
  </section>
  <section><h2>صورة العالم وخلفيته</h2>
    <p>حدد صورة من المكتبة للغلاف أو الخلفية؛ تُحفظ في مسودة فنية مستقلة ولا تتغير النسخة المنشورة تلقائيًا.</p>
    <form method="post" action="/admin/visual-studio" id="world-art-form">
      @csrf<input type="hidden" name="action" value="document_save">
      <input type="hidden" name="kind" value="world_art">
      <input type="hidden" name="id" id="art-doc-id">
      <input type="hidden" name="draft_revision" id="art-revision" value="1">
      <input type="hidden" name="slug" id="art-slug" required>
      <input type="hidden" name="world_id" id="art-world" required>
      <input type="hidden" name="title_ar" id="art-ar" required>
      <input type="hidden" name="title_en" id="art-en" required>
      <input type="hidden" name="position" id="art-position" value="1">
      <div class="form-grid">
        <div class="vs-image-field">
          <label for="art-cover">الغلاف</label>
          <select name="cover_asset_id" id="art-cover"><option value="">بدون صورة</option></select>
          <div class="vs-image-picker">
            <button type="button" class="vs-image-trigger" aria-haspopup="dialog" aria-expanded="false"
              aria-controls="vs-cover-options" aria-label="اختيار صورة غلاف العالم">
              <span class="vs-image-trigger-thumb" aria-hidden="true">🖼️</span>
              <span class="vs-image-trigger-title">بدون صورة</span><span aria-hidden="true">▾</span>
            </button>
            <div class="vs-image-popover" id="vs-cover-options" role="dialog" aria-label="صور أغلفة العوالم" hidden>
              <input type="search" class="vs-image-search" placeholder="ابحث باسم الصورة أو مسارها" aria-label="بحث عن صورة الغلاف">
              <div class="vs-image-results"></div><span class="vs-image-count"></span>
            </div>
          </div>
          <label for="world-cover-upload">رفع صورة غلاف من هذه الصفحة
            <input id="world-cover-upload" type="file" accept="image/png,image/jpeg,image/webp"></label>
          <button type="button" class="secondary" id="world-cover-upload-btn">رفع واختيار الغلاف</button>
        </div>
        <div class="vs-image-field">
          <label for="art-background">الخلفية</label>
          <select name="background_asset_id" id="art-background"><option value="">بدون صورة</option></select>
          <div class="vs-image-picker">
            <button type="button" class="vs-image-trigger" aria-haspopup="dialog" aria-expanded="false"
              aria-controls="vs-bg-options" aria-label="اختيار صورة خلفية العالم">
              <span class="vs-image-trigger-thumb" aria-hidden="true">🖼️</span>
              <span class="vs-image-trigger-title">بدون صورة</span><span aria-hidden="true">▾</span>
            </button>
            <div class="vs-image-popover" id="vs-bg-options" role="dialog" aria-label="صور خلفيات العوالم" hidden>
              <input type="search" class="vs-image-search" placeholder="ابحث باسم الصورة أو مسارها" aria-label="بحث عن صورة الخلفية">
              <div class="vs-image-results"></div><span class="vs-image-count"></span>
            </div>
          </div>
          <label for="world-background-upload">رفع صورة خلفية من هذه الصفحة
            <input id="world-background-upload" type="file" accept="image/png,image/jpeg,image/webp"></label>
          <button type="button" class="secondary" id="world-background-upload-btn">رفع واختيار الخلفية</button>
        </div>
      </div>
      <div class="vs-duo-preview">
        <figure><img id="world-cover-preview" alt="معاينة غلاف العالم"><span class="vs-preview-empty">لم يتم اختيار غلاف لهذا العالم</span><figcaption>الغلاف</figcaption></figure>
        <figure><img id="world-bg-preview" alt="معاينة خلفية العالم"><span class="vs-preview-empty">لم يتم اختيار خلفية لهذا العالم</span><figcaption>الخلفية</figcaption></figure>
      </div>
      <button>حفظ مسودة الصور</button><span class="vs-hint" id="world-art-hint"></span>
      <p id="world-image-upload-status" class="vs-hint" role="status"></p>
    </form>
  </section>
  <section class="vs-world-launch-panel" id="world-launch-panel">
    <h2>اعتماد صور العالم وفتح ظهوره في اللعبة</h2>
    <p>افتح العالم بعد حفظ اسمه والمرحلة الأولى وصورة الغلاف والخلفية. الصور تُنشر من نفس الصفحة بإصدار ثابت. إن لم تكن حزمة البازل منشورة، سيظهر العالم في التطبيق بحالة «المراحل قيد التجهيز» دون السماح باللعب.</p>
    <form method="post" action="/admin/visual-studio" id="world-launch-form"
      data-confirm="سيتم اعتماد صور العالم وفتح ظهوره في التطبيق. اللعب لن يصبح متاحًا قبل نشر حزمة المرحلة الأولى. هل تمت مراجعة جميع البيانات والصور؟">
      @csrf<input type="hidden" name="action" value="world_launch">
      <input type="hidden" name="id" id="world-launch-id">
      <input type="hidden" name="first_level_id" id="world-launch-first-level">
      <input type="hidden" name="art_document_id" id="world-launch-art-id">
      <input type="hidden" name="art_draft_revision" id="world-launch-art-revision">
      <p id="world-launch-status" class="vs-upload-status" aria-live="polite" role="status">احفظ العالم والمرحلة الأولى والصورتين للمتابعة.</p>
      <label class="check"><input name="content_qa_approved" type="checkbox" id="world-launch-qa" value="1" required>
        تم اعتماد اسم العالم وكود المرحلة الأولى والغلاف والخلفية ومعاينتهما بالعربية والإنجليزية</label>
      <label class="check"><input name="metadata_only_ack" type="checkbox" id="world-launch-metadata" value="1" required>
        أفهم أن فتح ظهور العالم لا يتيح اللعب قبل نشر حزمة بازل صحيحة من تبويب المراحل</label>
      <button type="submit" id="world-launch-button" disabled>✅ اعتماد ونشر العالم وصوره</button>
    </form>
    <details>
      <summary>تأكيد كلمة المرور قبل الاعتماد والنشر</summary>
      <form method="post" action="/admin/reauth" class="inline">
        @csrf<label>كلمة مرور الإدارة<input type="password" name="password"
          autocomplete="current-password" required></label>
        <button class="secondary">تأكيد الهوية</button>
      </form>
    </details>
    <p class="vs-hint">يُشترط تأكيد كلمة المرور خلال آخر عشر دقائق؛ لا يُنشر أي تعديل غير محفوظ.</p>
  </section>
</div>

<div class="vs-pane" id="pane-levels">
  <div class="vs-split">
    <section><h2>مراحل العالم</h2><p>المراحل مرتبطة بالعالم المختار أعلى الصفحة.</p>
      <div class="vs-card-list" id="level-list"></div>
      <button type="button" class="secondary" id="new-level">+ مرحلة جديدة</button>
    </section>
    <section><h2>معلومات المرحلة</h2>
      <form method="post" action="/admin/visual-studio" id="level-form">@csrf
        <input type="hidden" name="action" value="level_save">
        <label>معرف المرحلة<input name="id" id="level-id" pattern="[a-z0-9_]{3,100}" required></label>
        <div class="form-grid">
          <label>العالم<select name="world_id" id="level-world" required></select></label>
          <label>كود العرض (مثال 4-1)<input name="display_code" id="level-code" pattern="[0-9]+-[0-9]+" required></label>
          <label>الاسم بالعربية<input name="title_ar" id="level-ar" required></label>
          <label>English name<input name="title_en" id="level-en" required></label>
          <label>الترتيب<input type="number" name="position" id="level-position" min="1" value="1" required></label>
          <label>المرحلة السابقة<select name="previous_level_id" id="level-previous"><option value="">الأولى / بدون</option></select></label>
        </div>
        <p class="vs-hint">لا نغيّر هوية المرحلة أو ترتيبها بعد النشر حفاظًا على تقدم اللاعبين.</p>
        <button>حفظ بيانات المرحلة</button>
      </form>
      <div class="vs-level-image-panel">
        <h3>صورة المرحلة — من نفس صفحة المراحل</h3>
        <p class="vs-hint">يمكن رفع صورة للمرحلة ومعاينتها قبل حزمة البازل. تُحفظ مسودة ولا تظهر للاعب إلا عند اعتماد ZIP المرحلة. الصورة الفعلية داخل اللعب هي master.png من الحزمة المعتمدة.</p>
        <form method="post" action="/admin/visual-studio" id="level-image-form">
          @csrf<input type="hidden" name="action" value="level_image_save">
          <input type="hidden" name="level_id" id="level-image-level-id">
          <input type="hidden" name="image_document_id" id="level-image-doc-id">
          <input type="hidden" name="image_draft_revision" id="level-image-doc-revision">
          <div class="vs-image-field">
            <label for="level-image">اختر صورة المرحلة</label>
            <select id="level-image" name="image_asset_id"><option value="">بدون صورة</option></select>
            <div class="vs-image-picker">
              <button type="button" class="vs-image-trigger" aria-haspopup="dialog"
                aria-expanded="false" aria-controls="vs-level-image-options">
                <span class="vs-image-trigger-thumb" aria-hidden="true">🖼️</span>
                <span class="vs-image-trigger-title">بدون صورة</span>▾</button>
              <div class="vs-image-popover" role="dialog" aria-label="صور المراحل"
                id="vs-level-image-options" hidden>
                <input type="search" class="vs-image-search" placeholder="ابحث عن صورة المرحلة"
                  aria-label="ابحث عن صورة المرحلة">
                <div class="vs-image-results"></div><span class="vs-image-count"></span>
              </div>
            </div>
          </div>
          <img id="level-image-preview" class="vs-revision-thumb" alt="معاينة الصورة المختارة للمرحلة">
          <label for="level-image-upload">رفع صورة مرحلة جديدة PNG أو JPEG أو WebP
            <input id="level-image-upload" type="file" accept="image/png,image/jpeg,image/webp"></label>
          <button type="button" class="secondary" id="level-image-upload-btn">رفع الصورة واختيارها</button>
          <p id="level-image-state" class="vs-hint" role="status">احفظ المرحلة أولًا لاختيار صورتها.</p>
          <button type="submit" id="level-image-save-btn" disabled>حفظ مسودة صورة المرحلة</button>
        </form>
      </div>
      <form method="post" action="/admin/visual-studio" id="level-hide-form"
        data-confirm="إخفاء المرحلة عن البدايات الجديدة؟ لن تتغير المحاولات القديمة.">
        @csrf<input type="hidden" name="action" value="level_unpublish">
        <input type="hidden" name="id" id="unpublish-level-id">
        <label class="check"><input type="checkbox" name="content_qa_approved" value="1" required> أوافق على إخفاء المرحلة للمستخدمين الجدد</label>
        <button class="secondary">إخفاء المرحلة الحالية</button>
      </form>
    </section>
  </div>
  <section><h2>معاينة الصورة الأصلية والإصدار</h2>
    <div class="vs-level-preview">
      <figure><img id="level-master" alt="الصورة الرئيسية للمرحلة" /><figcaption id="level-image-caption">اختر مرحلة تحتوي إصدارًا مصورًا</figcaption></figure>
      <div>
        <div class="vs-revision-head"><h3>الإصدارات الحالية</h3>
          <label>عرض حسب عدد القطع
            <select id="level-piece-filter" aria-label="اختيار إصدار 16 أو 36 أو 64 أو 100 قطعة">
              <option value="">كل الأعداد</option><option value="16">16 قطعة</option>
              <option value="36">36 قطعة</option><option value="64">64 قطعة</option><option value="100">100 قطعة</option>
            </select>
          </label>
        </div>
        <div id="level-revisions" class="vs-card-list"></div>
        <p id="selected-revision-info" class="vs-hint">اختر إصدارًا لمعاينة صوره واعتماده.</p>
        <form method="post" action="/admin/visual-studio" id="level-publish-form"
          data-confirm="هل أكملت فعليًا اختبار كل الصور والقطع على جهاز وتريد اعتماد ونشر هذا الإصدار للمرحلة المحددة؟">
          @csrf<input type="hidden" name="action" value="content_publish">
          <input type="hidden" name="id" id="publish-revision-id">
          <input type="hidden" name="expected_level_id" id="publish-level-id">
          <input type="hidden" name="expected_piece_count" id="publish-piece-count">
          <input type="hidden" name="image_document_id" id="publish-level-image-id">
          <input type="hidden" name="image_draft_revision" id="publish-level-image-revision">
          <label class="check"><input type="checkbox" name="device_qa" value="1" id="publish-device-qa" required> تم اختبار هذا الإصدار (الصورة والقطع والأقنعة) على جهاز فعلي</label>
          <button type="submit" id="publish-level-btn" disabled>✅ اعتماد ونشر المرحلة وصورتها</button>
          <p class="vs-hint">النشر يفعّل هذه النسخة للاعبين الجدد فقط بعد تأكيد كلمة مرور الإدارة خلال آخر 10 دقائق.</p>
        </form>
        <form method="post" action="/admin/visual-studio" id="level-delete-form"
          data-confirm="سيُحذف الإصدار المختار غير المنشور مع ملفاته من مجلد العرض. لا يمكن التراجع من لوحة الإدارة. هل تريد المتابعة؟" hidden>
          @csrf<input type="hidden" name="action" value="content_delete">
          <input type="hidden" name="id" id="delete-revision-id">
          <input type="hidden" name="expected_level_id" id="delete-level-id">
          <input type="hidden" name="expected_piece_count" id="delete-piece-count">
          <label class="check"><input type="checkbox" name="delete_confirmed" value="1" id="delete-confirmed" required>
            أفهم أنني سأحذف هذا الإصدار غير المنشور فقط، وليس المرحلة أو النسخة المنشورة</label>
          <button type="submit" class="vs-danger-btn" id="delete-level-btn" disabled>🗑️ حذف الإصدار غير المنشور</button>
          <p class="vs-hint">للمالك فقط، بعد تأكيد كلمة المرور خلال آخر 10 دقائق. لن تُحذف أي محاولات لعب أو إصدار منشور.</p>
        </form>
        <details><summary>تأكيد كلمة المرور قبل النشر أو الحذف</summary>
          <form method="post" action="/admin/reauth" class="inline">
            @csrf<label>كلمة مرور الإدارة<input type="password" name="password" autocomplete="current-password" required></label>
            <button class="secondary">تأكيد الهوية</button>
          </form>
        </details>
        <p>رفع حزمة ZIP صحيحة يحافظ على كل صور القطع والأقنعة بنظام مراجعة غير قابل للتغيير.</p>
        <form method="post" action="/admin/visual-studio" enctype="multipart/form-data" id="level-upload-form">
          @csrf<input type="hidden" name="action" value="content_upload">
          <input type="hidden" name="expected_level_id" id="upload-level-id">
          <input type="hidden" name="expected_world_id" id="upload-world-id">
          <label>عدد قطع الحزمة
            <select name="expected_piece_count" id="upload-piece-count" required>
              <option value="auto">كشف تلقائي من ملف ZIP</option>
              <option value="16">16 قطعة</option><option value="36">36 قطعة</option>
              <option value="64">64 قطعة</option><option value="100">100 قطعة</option>
            </select>
          </label>
          <label>رفع ZIP المرحلة (level.json + manifest.json + master.png + pieces)
            <input type="file" id="upload-level-archive" name="archive" accept=".zip,application/zip" required>
          </label>
          <p id="upload-probe-status" class="vs-upload-status" role="status" aria-live="polite">سيتم اكتشاف العالم والمرحلة وعدد القطع من الحزمة ومراجعة المطابقة قبل الاستيراد.</p>
          <button type="submit" id="upload-level-button">فحص الحزمة وإنشاء إصدار جاهز</button>
          <p class="vs-hint">بعد الرفع تختار الإصدار من القائمة أعلاه وتضغط «اعتماد ونشر المرحلة وصورتها» من نفس الصفحة.</p>
        </form>
      </div>
    </div>
  </section>
  <section><h2>صور القطع وتوزيع البازل</h2>
    <p>معاينة صور القطع الأصلية لكل إصدار 16 / 36 / 64 / 100 قطعة. الملفات مصرح بعرضها للإدارة فقط، ومطابقة لبصمات SHA-256 المحفوظة.</p>
    <p id="level-piece-summary">اختر الإصدار من قائمة المراحل لعرض صور القطع.</p>
    <div id="level-pieces" class="vs-pieces"></div>
  </section>
</div>

<div class="vs-pane" id="pane-assets">
  <section><h2>أضف صور العوالم والمباني والخلفيات</h2>
    <form method="post" action="/admin/visual-studio" enctype="multipart/form-data" class="vs-upload">
      @csrf<input type="hidden" name="action" value="media_upload">
      <label>الصورة PNG / JPEG / WebP (حتى 8MB؛ لا SVG تنفيذي)<input type="file" name="image" accept="image/png,image/jpeg,image/webp" required></label>
      <button>رفع الصورة إلى المكتبة</button>
    </form>
    <p>الصور تضاف للمكتبة فقط؛ لا تظهر للاعب قبل نشر المحتوى المرتبط بها. يُستخدم اسم ملف UUID لتجنب الاستبدال.</p>
    <div class="form-grid">
      <label>المجموعة<select id="asset-group"><option value="">كل المجموعات</option></select></label>
      <label>ابحث داخل الصور<input id="asset-search" placeholder="اسم الصورة أو نوعها أو معرفها"></label>
    </div>
    <div id="asset-grid" class="vs-gallery"></div>
    <form method="post" action="/admin/visual-studio" id="asset-label-form">
      @csrf<input type="hidden" name="action" value="media_label">
      <input type="hidden" name="id" id="asset-label-id" required>
      <h3>تسمية الصورة المختارة</h3>
      <p id="asset-label-status">اضغط على صورة لإضافة اسم واضح بالعربي والإنجليزي.</p>
      <div class="form-grid">
        <label>اسم الصورة بالعربية<input name="label_ar" id="asset-label-ar" maxlength="120" required></label>
        <label>English asset name<input name="label_en" id="asset-label-en" maxlength="120" required></label>
      </div>
      <button>حفظ اسم الصورة</button>
    </form>
  </section>

<section aria-label="صور منتجات المتجر">
  <h2>صور المتجر — Shop Product Artwork</h2>
  <p>اختر صورة مرفوعة من المكتبة لكل منتج. الأسعار والمكافآت لا تتغير، والصور تُعرض للاعب مع SHA-256.</p>
  @foreach($offers as $offer)
    <form method="post" action="/admin/visual-studio" class="form-grid">
      @csrf
      <input type="hidden" name="action" value="shop_art_save">
      <input type="hidden" name="offer_id" value="{{ $offer['id'] }}">
      <label>{{ $offer['id'] }}
        <select name="media_id">
          <option value="">الصورة الافتراضية</option>
          @foreach($media as $asset)
            @if(\Illuminate\Support\Str::isUuid($asset->id))
              <option value="{{ $asset->id }}" @selected(($shopArt[$offer['id']]??'')===$asset->id)>
                {{ $asset->label_ar ?: $asset->label_en ?: $asset->id }}
              </option>
            @endif
          @endforeach
        </select>
      </label>
      <button type="submit">حفظ صورة المنتج</button>
    </form>
  @endforeach
  <form method="post" action="/admin/visual-studio">
    @csrf
    <input type="hidden" name="action" value="shop_art_publish">
    <label><input type="checkbox" name="content_qa_approved" value="1" required>
      راجعت صور المنتجات وأوافق على نشر اختيارات المسودة للاعبين
    </label>
    <button type="submit">نشر صور المتجر المعتمدة</button>
    <p>يتطلب إعادة مصادقة المسؤول وفق سياسة النشر الحالية.</p>
  </form>
</section>
</div>

<div class="vs-pane" id="pane-villages">
  <div class="vs-village-top">
    <section><h2>القرى المتعددة</h2>
      <p>كل قرية لها معرف وخلفية وتوزيع مستقل، ويمكن إنشاء عدة قرى داخل العالم الواحد.</p>
      <label>اختر قرية أو أنشئ واحدة جديدة<select id="village-picker"></select></label>
      <button type="button" class="secondary" id="new-village">+ قرية جديدة</button>
      <form method="post" action="/admin/visual-studio" id="village-form">
        @csrf<input type="hidden" name="action" value="document_save">
        <input type="hidden" name="kind" value="village_scene">
        <input type="hidden" name="id" id="scene-id">
        <input type="hidden" name="draft_revision" id="scene-revision" value="1">
        <input type="hidden" name="objects_json" id="scene-objects" value="[]">
        <input type="hidden" name="scene_mode" id="scene-mode" value="restoration_map">
        <input type="hidden" name="restoration_json" id="scene-restoration" value="">
        <div class="form-grid">
          <label>معرّف القرية<input name="slug" id="scene-slug" pattern="[a-z0-9_-]{3,80}" required></label>
          <label>العالم<select name="world_id" id="scene-world" required></select></label>
          <label>اسم القرية بالعربية<input name="title_ar" id="scene-ar" required></label>
          <label>English village name<input name="title_en" id="scene-en" required></label>
          <label>الترتيب<input name="position" id="scene-position" type="number" min="1" value="1" required></label>
          <label class="vs-legacy-only">خلفية القرية<select name="background_asset_id" id="scene-bg"><option value="">بدون خلفية</option></select></label>
        </div>
        <div class="vs-mode-tabs" role="group" aria-label="نوع تصميم القرية">
          <button type="button" id="mode-restoration" class="secondary is-active" aria-pressed="true">✨ ترميم من صورة القرية</button>
          <button type="button" id="mode-legacy" class="secondary" aria-pressed="false">مبانٍ منفصلة (قديمة)</button>
        </div>
        <div id="vs-panorama-fields" class="vs-restoration-images">
          <p class="vs-hint">اختَر صورتين متطابقتين لنفس القرية. المعاينة تطابق الصورة بالكامل بدون قص، ويمكن رفع الصور من «مكتبة الصور».</p>
          <div class="form-grid">
            <div class="vs-image-field">
              <label for="scene-locked">صورة القرية المطفية (قبل الترميم)</label>
              <select id="scene-locked"><option value="">اختر الصورة المطفية</option></select>
              <div class="vs-image-picker">
                <button type="button" class="vs-image-trigger" aria-haspopup="dialog" aria-expanded="false"
                  aria-controls="vs-scene-locked-options"><span class="vs-image-trigger-thumb" aria-hidden="true">🖼️</span><span class="vs-image-trigger-title">اختر الصورة المطفية</span>▾</button>
                <div class="vs-image-popover" id="vs-scene-locked-options" role="dialog" aria-label="اختر صورة القرية المطفية" hidden>
                  <input type="search" class="vs-image-search" placeholder="ابحث في صور القرية" aria-label="البحث عن صورة القرية المطفية">
                  <div class="vs-image-results"></div><span class="vs-image-count"></span>
                </div>
              </div>
              <label class="vs-inline-upload" for="scene-locked-upload">رفع الصورة المطفية مباشرة
                <input type="file" id="scene-locked-upload" accept="image/png,image/jpeg,image/webp">
              </label>
              <button type="button" class="secondary" id="scene-locked-upload-btn">رفع واختيار الصورة المطفية</button>
            </div>
            <div class="vs-image-field">
              <label for="scene-restored">صورة القرية المنورة (بعد الترميم)</label>
              <select id="scene-restored"><option value="">اختر الصورة المنورة</option></select>
              <div class="vs-image-picker">
                <button type="button" class="vs-image-trigger" aria-haspopup="dialog" aria-expanded="false"
                  aria-controls="vs-scene-restored-options"><span class="vs-image-trigger-thumb" aria-hidden="true">🖼️</span><span class="vs-image-trigger-title">اختر الصورة المنورة</span>▾</button>
                <div class="vs-image-popover" id="vs-scene-restored-options" role="dialog" aria-label="اختر صورة القرية المنورة" hidden>
                  <input type="search" class="vs-image-search" placeholder="ابحث في صور القرية" aria-label="البحث عن صورة القرية المنورة">
                  <div class="vs-image-results"></div><span class="vs-image-count"></span>
                </div>
              </div>
              <label class="vs-inline-upload" for="scene-restored-upload">رفع الصورة المنورة مباشرة
                <input type="file" id="scene-restored-upload" accept="image/png,image/jpeg,image/webp">
              </label>
              <button type="button" class="secondary" id="scene-restored-upload-btn">رفع واختيار الصورة المنورة</button>
            </div>
          </div>
          <p id="vs-dimension-status" class="vs-hint" role="status">اختَر صورتين لعرض المطابقة بينهما.</p>
        </div>
        <button>حفظ مسودة القرية والتوزيع</button>
      </form>
    </section>
  </div>
  <section><h2>تعريف مبنى أو عنصر ديكور</h2>
    <p>سجّل صورة المبنى واسمه وراجعها قبل إضافة نسخ منه لأي قرية.</p>
    <label>مبنى مسجل<select id="item-picker"><option value="">+ مبنى جديد</option></select></label>
    <form method="post" action="/admin/visual-studio" id="item-form">
      @csrf<input type="hidden" name="action" value="document_save">
      <input type="hidden" name="kind" value="village_item">
      <input type="hidden" name="id" id="item-id">
      <input type="hidden" name="draft_revision" id="item-revision" value="1">
      <div class="form-grid">
        <label>معرف العنصر<input name="slug" id="item-slug" pattern="[a-z0-9_-]{3,80}" required placeholder="golden_windmill"></label>
        <label>العالم (اختياري)<select name="world_id" id="item-world"><option value="">كل العوالم</option></select></label>
        <label>الاسم العربي<input name="title_ar" id="item-ar" required></label>
        <label>English name<input name="title_en" id="item-en" required></label>
        <label>الترتيب<input type="number" name="position" id="item-position" value="1" min="1" required></label>
        <label>الصورة<select name="image_asset_id" id="item-image" required></select></label>
      </div>
      <img id="item-image-preview" class="vs-revision-thumb" alt="معاينة صورة المبنى">
      <button>حفظ تعريف المبنى</button>
    </form>
  </section>
  <div class="vs-village-workspace" id="village-workspace">
    <section class="vs-village-stage-panel" aria-labelledby="village-stages-title">
      <h2 id="village-stages-title">صور المراحل — اسحب وضعها على القرية</h2>
      <p class="vs-hint">اختَر صورة المرحلة واسحبها مباشرة إلى المبنى على الصورة المقابلة. اسحب زوايا التحديد لضبط حدوده.</p>
      <div id="stage-gallery" class="vs-gallery vs-stage-gallery" role="group" aria-label="صور مراحل العالم المختار"></div>
      <div class="vs-legacy-only">
        <p>المباني القديمة: اضغط صورة لإضافتها واسحبها على الخلفية.</p>
        <div id="building-gallery" class="vs-gallery vs-building-gallery"></div>
      </div>
      <div class="vs-village-publish" id="village-publish-panel">
        <h3>اعتماد ونشر القرية</h3>
        <p id="village-publish-state" role="status" aria-live="polite">احفظ مسودة القرية أولًا قبل اعتمادها ونشرها.</p>
        <form method="post" action="/admin/visual-studio" id="village-publish-form"
          data-confirm="سيتم نشر آخر مسودة محفوظة لهذه القرية للاعبين. هل تم اختبار الصورة واللغتين والحدود بالكامل؟">
          @csrf<input type="hidden" name="action" value="document_publish">
          <input type="hidden" name="id" id="village-publish-id">
          <input type="hidden" name="draft_revision" id="village-publish-revision">
          <label class="check"><input type="checkbox" name="content_qa_approved" id="village-publish-qa"
            value="1" required> راجعت صور القرية وربط المراحل والمعاينة واللغتين</label>
          <button type="submit" id="village-publish-button" disabled>✅ اعتماد ونشر القرية المختارة</button>
        </form>
        <details>
          <summary>تأكيد كلمة المرور قبل النشر</summary>
          <form method="post" action="/admin/reauth" class="inline">
            @csrf
            <label>كلمة المرور<input name="password" type="password" autocomplete="current-password" required></label>
            <button type="submit" class="secondary">تأكيد الهوية</button>
          </form>
        </details>
        <p class="vs-hint">النشر يتطلب تأكيد كلمة المرور خلال آخر 10 دقائق. لا يتم نشر أي تعديلات غير محفوظة.</p>
      </div>
    </section>
    <section class="vs-full-preview-section" aria-labelledby="village-preview-title"><h2 id="village-preview-title">معاينة القرية كاملة — ترميم مبنى بمبنى</h2>
    <p>الصورة تملأ المحرر بنفس أبعاد الأصل؛ لا تضبط X وY يدويًا. اختر صورة المرحلة واسحبها مباشرة إلى المبنى في القرية.</p>
    <div class="vs-restoration-toolbar" id="vs-restoration-toolbar">
      <label>عرض المحاكاة<select id="scene-preview-mode">
        <option value="none">كل المباني مطفية</option>
        <option value="completed">تمت المرحلة ولم يتم الترميم (تظل مطفية)</option>
        <option value="restored">إظهار الترميم المنفذ</option>
        <option value="all">كل القرية منورة (للمعاينة فقط)</option>
      </select></label>
      <label>محاكاة عدد المباني المرممة <input id="scene-preview-progress" type="range" min="0" max="6" value="0" step="1"></label>
      <strong id="scene-preview-count" aria-live="polite">0 / 6</strong>
      <label class="check"><input id="scene-grid-toggle" type="checkbox"> إظهار خطوط التوجيه</label>
    </div>
    <div class="vs-editor">
      <div class="vs-canvas-wrap">
        <div id="village-canvas" class="vs-canvas" role="region" aria-label="معاينة القرية بالكامل والسحب المباشر لمناطق المراحل">
          <img id="village-base-image" class="vs-panorama-base" alt="خلفية القرية المطفية بكامل أبعادها" draggable="false">
          <div class="vs-grid-overlay" aria-hidden="true"></div>
          <div id="village-objects"></div>
          <div id="village-bright-layers" aria-hidden="true"></div>
          <svg id="village-restoration-overlay" class="vs-restoration-overlay" viewBox="0 0 1000 1000" preserveAspectRatio="none" aria-label="مناطق ترميم المباني"></svg>
          <div id="village-canvas-empty" class="vs-canvas-empty">اختر صورة القرية المطفية من الأعلى لبدء تحديد المباني</div>
        </div>
        <p>اسحب صورة المرحلة من المكتبة إلى مكان المبنى، وبعدها حرّك المنطقة أو اسحب نقاط حدودها. الإضاءة في المعاينة محاكاة فقط، ولا تغيّر بيانات اللاعبين.</p>
      </div>
      <div class="vs-inspector">
        <div id="vs-restoration-inspector">
          <h3>المبنى المرتبط بالمرحلة</h3>
          <p id="zone-selection-label">اسحب صورة مرحلة إلى مكان المبنى على القرية</p>
          <p id="zone-selection-status" class="vs-hint">بعد الفوز بالمرحلة يظهر المبنى «جاهز للترميم»؛ ولا ينور إلا بعد تأكيد الترميم داخل اللعبة.</p>
          <button type="button" class="secondary" id="zone-add-vertex">+ إضافة نقطة للحدود</button>
          <button type="button" class="secondary" id="zone-remove">حذف ربط المبنى بالمرحلة</button>
          <p class="vs-hint">كل صورة مرحلة تقابل مبنى واحدًا. يمكنك تعديل مكان وحدود أي مبنى مباشرة على الصورة.</p>
        </div>
        <div id="vs-legacy-inspector">
        <h3>إعدادات العنصر المحدد</h3>
        <p id="object-label">اختر مبنى من الخريطة</p>
        <label>النوع (بصري)<select id="object-type"><option value="">عنصر ديكور</option><option value="cottage">Cottage</option><option value="windmill">Windmill</option></select></label>
        <div class="form-grid">
          <label>الحالة / Stage<input type="number" id="object-stage" min="0" max="4" value="0"></label>
          <label>الحجم<input type="range" id="object-scale" min=".1" max="4" step=".05" value="1"></label>
          <label>الطبقة Z<input type="number" id="object-z" min="-100" max="100" value="0"></label>
          <label>X %<input type="number" id="object-x" min="0" max="100" step=".1"></label>
          <label>Y %<input type="number" id="object-y" min="0" max="100" step=".1"></label>
        </div>
        <button type="button" class="secondary" id="remove-object">حذف من المشهد</button>
        <p class="vs-hint">التعديل على المشهد مسودة حتى تضغط «حفظ»؛ لا يمس نسخة اللاعب المنشورة.</p>
        </div>
      </div>
    </div>
    </section>
  </div>
</div>

<div class="vs-pane" id="pane-publish">
  <section><h2>مسودة مقابل المنشور</h2>
    <p>راجع الاسم والصورة ومكان المباني قبل الموافقة. النشر ليس حفظًا تلقائيًا؛ يحتفظ النظام بتاريخ إصدارات منفصل.</p>
    <label>اختر قرية أو عالمًا للمقارنة بين المسودة والمنشور
      <select id="compare-picker"><option value="">اختر المحتوى</option></select>
    </label>
    <div class="vs-compare">
      <figure><figcaption>معاينة المسودة الحالية</figcaption><div id="compare-draft" class="vs-mini-scene"></div></figure>
      <figure><figcaption>النسخة المنشورة بالفعل</figcaption><div id="compare-live" class="vs-mini-scene"></div></figure>
    </div>
    <div class="vs-publish-grid" id="draft-list">
      @foreach($documents as $doc)
      <article>
        <small>{{ ['village_scene'=>'قرية','village_item'=>'مبنى','world_art'=>'صور عالم'][$doc['kind']] ?? $doc['kind'] }}</small>
        <h3>{{ $doc['title']['ar'] ?? $doc['slug'] }}</h3>
        <p>{{ $doc['slug'] }} · مسودة {{ $doc['draft_revision'] }} / منشور {{ $doc['live_revision'] }}</p>
        <span class="vs-state">{{ $doc['state']==='published'?'منشور':'مسودة' }}</span>
        <form method="post" action="/admin/visual-studio" data-confirm="هل تم اختبار المحتوى وتريد نشر هذه المسودة؟">
          @csrf<input type="hidden" name="action" value="document_publish">
          <input type="hidden" name="id" value="{{ $doc['id'] }}">
          <input type="hidden" name="draft_revision" value="{{ $doc['draft_revision'] }}">
          <label class="check"><input type="checkbox" name="content_qa_approved" value="1" required> تم التحقق من المعاينة واللغتين</label>
          <button>نشر إصدار المسودة</button>
        </form>
      </article>
      @endforeach
    </div>
  </section>
  <section><h2>إصدارات المراحل الجاهزة للنشر</h2>
    <p>حزم المراحل المستوردة تمر بفحص الصور والقطع والأقنعة والـSHA-256 قبل ظهورها هنا.</p>
    <div class="vs-publish-grid">
      @foreach($revisions as $rev)
      @if($rev->state==='ready')
      <article><h3>{{ $rev->level_id }}</h3><p>Revision {{ substr($rev->revision,0,16) }}</p>
        <img class="vs-revision-thumb" src="/admin/visual-studio/master/{{ $rev->id }}" alt="معاينة الصورة الأصلية">
        <form method="post" action="/admin/visual-studio" data-confirm="تأكيد النشر بعد QA الفعلي؟">
        @csrf<input type="hidden" name="action" value="content_publish">
        <input type="hidden" name="id" value="{{ $rev->id }}">
        <input type="hidden" name="expected_level_id" value="{{ $rev->level_id }}">
        <input type="hidden" name="expected_piece_count" value="{{ (int) $rev->piece_count }}">
        <label class="check"><input type="checkbox" name="device_qa" value="1" required> تم الاختبار على الجهاز</label>
        <button>نشر هذه المرحلة</button></form>
      </article>
      @endif
      @endforeach
    </div>
  </section>
  <details><summary>تأكيد الهوية قبل النشر</summary>
    <form method="post" action="/admin/reauth" class="inline">
      @csrf<label>كلمة المرور<input name="password" type="password" autocomplete="current-password" required></label><button class="secondary">تأكيد</button>
    </form>
  </details>
</div>
<footer>Draft-first · Assets are referenced by immutable identifiers · No changes to player balances or progress · {{ now()->utc()->format('Y-m-d H:i') }} UTC</footer>
</main>
<template id="vs-data">{!! $studioDataJson !!}</template>
<script src="{{ asset('visual-studio.js') }}?v={{ filemtime(public_path('visual-studio.js')) }}" defer></script>
</body></html>