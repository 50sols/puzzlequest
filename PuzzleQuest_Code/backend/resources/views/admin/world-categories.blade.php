<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>تصنيفات العوالم · PuzzleQuest</title>
<style>{!! file_get_contents(resource_path('css/admin.css')) !!}</style>
</head><body><aside><a class="brand" href="/admin">PuzzleQuest<span>لوحة التحكم</span></a>
<nav><a href="/admin/module/2">العوالم والمراحل</a><a class="active" href="/admin/world-categories">تصنيفات العوالم</a>
<a href="/admin/module/13">إعدادات النظام</a></nav></aside>
<main class="workspace"><header><div><div class="eyebrow">PUZZLEQUEST / WORLD CATEGORIES</div>
<h1>إدارة تصنيفات العوالم</h1></div><a class="pill" href="/admin">الرئيسية</a></header>
@if(session('success'))<div class="notice success">{{ session('success') }}</div>@endif
@if($errors->any())<div class="notice error">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div>@endif
<p>ست تصنيفات مبدئية، ويمكنك تعديلها أو إنشاء تصنيفات أخرى. تُعرض أيقونة اللعبة تلقائيًا عندما لا توجد صورة خاصة بالتصنيف.</p>
<div class="cards">
@foreach($categories as $category)
<article><h2>{{ \App\Support\Json::read($category->title)['ar']??$category->id }}</h2>
@if($category->image_path)<img src="/world-categories/{{ $category->id }}/image" alt="" style="width:100%;max-width:180px;aspect-ratio:16/9;object-fit:cover;border-radius:12px">
@else <strong>🧩 PuzzleQuest</strong> @endif
<small>{{ $category->id }} · {{ $category->published?'ظاهر':'مخفي' }}</small>
<form method="post" action="/admin/world-categories" enctype="multipart/form-data">@csrf
<label>معرّف التصنيف<input name="id" readonly value="{{ $category->id }}"></label>
<label>الاسم العربي<input name="title_ar" required value="{{ \App\Support\Json::read($category->title)['ar']??'' }}"></label>
<label>English<input name="title_en" required value="{{ \App\Support\Json::read($category->title)['en']??'' }}"></label>
<label>الترتيب<input name="position" type="number" min="1" value="{{ $category->position }}"></label>
<label>النشر<select name="published"><option value="1" @selected($category->published)>ظاهر</option>
<option value="0" @selected(!$category->published)>مخفي</option></select></label>
<label>تغيير الصورة (JPG/PNG/WEBP، حد 2MB)<input type="file" name="image" accept="image/png,image/jpeg,image/webp"></label>
<button>حفظ التصنيف</button></form></article>
@endforeach
</div>
<section><h2>إضافة تصنيف جديد</h2>
<form method="post" action="/admin/world-categories" enctype="multipart/form-data">@csrf
<div class="form-grid"><label>المعرّف اللاتيني<input name="id" pattern="[a-z][a-z0-9_-]*" required></label>
<label>العربي<input name="title_ar" required></label><label>English<input name="title_en" required></label>
<label>الترتيب<input type="number" name="position" value="7" min="1" required></label>
<label>الصورة<input type="file" name="image" accept="image/png,image/jpeg,image/webp"></label>
<input type="hidden" name="published" value="1"></div><button>إضافة</button></form>
</section>
<section><h2>توزيع العوالم الحالية على التصنيفات</h2>
@foreach($worlds as $world)
<form method="post" action="/admin/world-categories/assign" style="margin-bottom:12px">@csrf
<input type="hidden" name="world_id" value="{{ $world->id }}">
<label>{{ \App\Support\Json::read($world->title)['ar']??$world->id }}
<select name="category_id">@foreach($categories as $category)
<option value="{{ $category->id }}" @selected($world->category_id===$category->id)>
{{ \App\Support\Json::read($category->title)['ar']??$category->id }}</option>
@endforeach</select></label><button>حفظ توزيع العالم</button></form>
@endforeach</section>
@if($admin->role==='owner')
<section><h2>تحديث Android الإجباري</h2>
<p>اضبط أقل Version Code مسموح <strong>فقط بعد تأكيد أن هذا الإصدار متاح للمستخدمين في Google Play</strong>.
لو تعطل اتصال التطبيق لن يستطيع إثبات وجود تحديث جديد؛ لا تعتبر بيانات الإصدار في الخادم إثباتًا لتوفره في المتجر.</p>
<form method="post" action="/admin/world-categories/update-policy">@csrf
<label>Minimum Android Version Code<input type="number" min="0" name="min_version_code" value="{{ $minAndroid }}" required></label>
<label>رابط Google Play<input type="url" name="store_url" value="{{ $androidUrl }}" required></label>
<button>تفعيل السياسة</button></form></section>
<section><h2>الغرف الصوتية للتحديات المباشرة</h2>
<p>الصوت اختياري بين اللاعبين، ولا يُسجل على السيرفر. لتحسين الاتصال بين شبكات مختلفة، أضف خادم TURN متوافقًا مع coturn REST API. عند عدم ضبطه يستخدم التطبيق STUN وقد يتعذر الاتصال عبر بعض الشبكات.</p>
<form method="post" action="/admin/world-categories/voice-policy">@csrf
<label>TURN URL<input name="turn_url" value="{{ $arenaTurnUrl }}" placeholder="turns:turn.example.com:5349?transport=tcp"></label>
<label>Shared secret (اتركه فارغاً للحفاظ على الحالي)<input name="turn_secret" type="password" autocomplete="new-password" minlength="16"></label>
<p>{{ $arenaTurnConfigured?'مفتاح TURN محفوظ ومشفّر':'لم يُضبط مفتاح TURN' }}</p>
<label><input type="checkbox" name="clear_turn" value="1">إزالة إعداد TURN</label><button>حفظ إعدادات الصوت</button></form></section>
@endif
</main></body></html>
