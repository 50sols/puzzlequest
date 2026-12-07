# PuzzleQuest Dashboard v1.0.9 — ChatGPT Bulk World & Level Import

**Supported upgrade:** v1.0.8 → v1.0.9 only, `cpanel_fixed_subdomain_v1`, PHP 8.3+.
**Scope:** Laravel dashboard + compiled browser JS/CSS, versioned JSON template and assistant prompt; no database migration or Composer dependency change.

## ميزة الاستيراد الجماعي

- صفحة **إدارة اللعبة المرئية → Bulk Import — ChatGPT** لإنشاء عالم جديد مع صورته وغلافه وصور المراحل وحزم البازل الجاهزة مرة واحدة.
- زر تنزيل `world-bulk-template.json` وتعليمات ChatGPT العربية التي تجمع أسماء العالم والمراحل بالعربي والإنجليزي، الصور، أرقام المراحل، وعدد قطع كل نسخة.
- ZIP واحدة تحتوي `world.json` و`images/` و`puzzles/`؛ كل بازل داخلي يتبع عقد `level.json`، `manifest.json`، `master.png` (960×960)، قطع PNG وأقنعة SVG.
- **Verify & Preview:** فحص الحجم، المسارات، JSON، الهوية، الصور، SHA-256 وأسماء الملفات دون تعديل قاعدة البيانات.
- **Import All as Drafts:** تأكيد World ID، تطابق SHA-256 للباكدج، واختبار هندسة وبيكسلات كل بازل عبر `Content::validate` قبل إنشاء عالم ومراحله الجديدة؛ مسودات فقط، ولا يوجد نشر تلقائي.
- حماية owner/content وCSRF وrate limiting وSafeZip ورفض ازدواج الهوية/الأسماء/المسارات ونسخ الصور بصيغة PNG آمنة وإزالة الملفات الجديدة عند فشل العملية.
- الحزم بحد أعلى 40 مرحلة و512 MiB. لو PHP upload_max_filesize/post_max_size أصغر، عدل حدود الاستضافة في cPanel.

## التثبيت والتوافق

1. تأكد أن الداشبورد المثبت **v1.0.8**. لا تستخدم هذه الحزمة مباشرة فوق 1.0.7 أو Setup على موقع مثبت.
2. **Settings → System → System Updates → Backup Now → Verify Package**؛ تأكد من توقيع Ed25519 الموثوق ومن مطابقة المصدر والإصدار.
3. بعد اختبار upgrade على cPanel Staging، ارفع `PuzzleQuest-Update-v1.0.9.zip` عبر لوحة الإدارة، ولا تفك ملفات payload يدويًا.
4. راجع Health Check، ثم ارفع عالمًا جديدًا من صفحة Bulk Import، افحص الـPreview، استورد المسودات، ثم راجع واعتمد العالم والمراحل منفردةً بعد QA على جهاز فعلي.

## حدود التسليم

- لا تغيّر الحزمة `.env` ولا كلمات المرور وUploads أو المستخدمين أو الاقتصاد أو مكافآت اللعبة أو التقدم أو العوالم المنشورة والإصدارات غير القابلة للتعديل.
- المحتوى المستورد لا يظهر في Flutter للاعبين حتى اعتماد نشره؛ وظهوره الصحيح يحتاج اختبار APK والجهاز والسيناريوهات السابقة من Issue #2.
- نجاح CI أو توليد ZIP تجريبي بتوقيع مؤقت لا يعني إصدارًا موقعًا بمفتاح الإنتاج أو نجاح ترقية cPanel Staging.
- تبقى PR #1 Draft وIssue #3 مفتوحتين حتى تحقق اختبارات Laravel/JS/Flutter والأمان وQA الفعلي وموافقة المالك.
