# PuzzleQuest — أول إصدار Google Play (Upload Key + Signed AAB)

> إعداد مصدر فقط. لا يوجد مفتاح توقيع خاص في GitHub أو في هذه الوثيقة. لا تدّعِ أن AAB جاهز للنشر إلا بعد نجاح بناء حقيقي من نفس SHA، فحص شهادة الرفع، واختبار جهاز فعلي وخلفية الإنتاج.

## الوضع الحالي
- آخر مصدر للتجهيز: فرع الإصلاح `fix/level-content-download-cpanel-20261126`، الذي يتضمن تعديلات حدود البازل. مسار التوقيع يدمج فيه عبر PR منفصل.
- الحزمة الأصلية: `com.puzzlequest50sols.com`، ومشروع Firebase `puzzlequest50sols`.
- أول نسخة متجر مخطط لها: `versionName=1.2.1` و`versionCode=7` **فقط إذا بقيت الأكواد 1..6 غير مستخدمة في Play Console**. راجع أحدث App Bundle قبل التشغيل.
- إصدار Play يستهدف Android API 36، ويفرض عدم تفعيل Build Flags الخاصة بـQA أو نسخ Firebase التشخيصية.
- ملف QA APK الذي ينتهي بـ`.qa` أو الموقَّع Debug ليس صالحًا للرفع.

## 1. إنشاء مفتاح Upload Key على الماك — مرة واحدة فقط

استخدم ملف `PuzzleQuest_Code/Game/tool/CREATE_PLAY_UPLOAD_KEY_MAC.command` الموجود في **الفرع الجديد نفسه**. راجع مصدره ثم شغله في Terminal على جهازك فقط:

```bash
bash CREATE_PLAY_UPLOAD_KEY_MAC.command
```

> نفّذ الأمر من المجلد الذي حفظت فيه الملف. يحتاج `keytool` (JDK 17 أو أحدث). ينشئ ملفًا محليًا داخل `~/.puzzlequest-play-upload/PuzzleQuest-Upload-Key.jks`، دون توليد مفاتيح على GitHub أو نسخها إلى المستودع.

أدخل كلمة مرور طويلة وعشوائية (من Password Manager) عند مطالبة `keytool`. عند سؤال كلمة مرور المفتاح اضغط Enter لاستعمال نفس كلمة المرور، أو احتفظ بكلمتي مرور مستقلتين. احفظ كلمتي المرور والـAlias `puzzlequest_upload` بأمان.

**لا ترسل ملف .jks أو كلمة المرور أو النص Base64 في محادثة أو Issue أو PR.** احفظ نسخة احتياطية مشفرة خارج جهازك؛ لا تستبدل هذا المفتاح عند كل إصدار. مفتاح Upload Key غير مفتاح توقيع توزيع Google Play App Signing، ويمكن إدارة إعادة ضبط Upload Key لاحقًا من Play Console وفق إجراء Google الرسمي.

## 2. تخزين Secrets على GitHub

في `https://github.com/50sols/puzzlequest/settings/environments` أنشئ بيئة `play-production` واحمها بـ **Required reviewers** مناسبين. تحت Environment secrets أضف:

| Secret | المحتوى الذي تدخله بنفسك |
|---|---|
| `ANDROID_KEYSTORE_BASE64` | محتوى الملف المحلي `ANDROID_KEYSTORE_BASE64.txt` كله؛ سطر واحد |
| `ANDROID_KEYSTORE_PASSWORD` | كلمة مرور Keystore الأصلية |
| `ANDROID_KEY_ALIAS` | `puzzlequest_upload` |
| `ANDROID_KEY_PASSWORD` | كلمة مرور المفتاح، وهي نفسها إذا ضغطت Enter |

لنسخ Base64 إلى حافظة Mac **دون طباعته على الشاشة**:

```bash
pbcopy < "$HOME/.puzzlequest-play-upload/ANDROID_KEYSTORE_BASE64.txt"
```

ثم Paste داخل GitHub Secret فقط. احذف ملف Base64 النصي المحلي بعد الحفظ: `rm "$HOME/.puzzlequest-play-upload/ANDROID_KEYSTORE_BASE64.txt"`. **لا تحذف ملف .jks الأصلي.**

لا تحتاج `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` للتحميل اليدوي للـAAB؛ هذا الـWorkflow لا ينشر تلقائيًا، ولا يطلب صلاحية Google Play API.

## 3. Build Workflow

الملف `.github/workflows/puzzlequest-play-aab.yml` يعمل بـ **workflow_dispatch فقط**، ويشترط SHA كامل، ويرفض Secret ناقص أو غير صالح. لا يعمل على Push/PR، ولا يرفع شيئًا إلى Play Console.

**ملاحظة GitHub مهمة:** لا يظهر زر `Run workflow` للـWorkflow الجديد عادةً قبل دمج ملفه في الفرع الافتراضي `main`. يجب الانتهاء من مراجعة ودمج الكود الموافق للشروط أولًا. عند تشغيله، اختر ref يحتوي على ملف Workflow وإعدادات Gradle الجديدة، وأدخل SHA المراجَع لذلك الـref.

الإدخالات المقترحة للإصدار الأول:
- `expected_sha`: SHA الكامل للـCommit المراجع (40 حرفًا)، **ليس SHA القديم قبل التعديلات**.
- `version_name`: `1.2.1`.
- `version_code`: `7` إن كان غير مستخدم.
- `enable_push`: `false` افتراضيًا حتى إثبات استقبال FCM وPOST /push/devices على جهاز فعلي.
- `enable_paid_ads`: `false` افتراضيًا حتى اكتمال تهيئة الوحدات الحقيقية واختبار AdMob SSV. الإعلانات التجريبية ممنوعة تمامًا في بناء Play، وتُعطّل الإعلانات لو لم تُعتمد.

ينفذ Workflow تثبيت Flutter 3.47.6 وJava 17 وAndroid API 36، يفحص المصدر والـFirebase والـSHA والنسخة والاعتمادات، ثم `flutter analyze` و`flutter test`. **يُعيد Flutter حل اعتماداته ثم يتحقق من SHA-256 `ceb79f3250cd040b6d86c2ac37be22717682d8240d209dc6d44c9b788185b76d` المحدد من `pubspec.lock` المستخرج من اختبار QA الناجح Run #46393539784/Artifact #15364763143، ويرفض أي اختلاف بدل تمرير تحديثات غير مراجعة.** لا يُعد هذا بديلًا عن تحديث ملف Lockfile بالمستودع لاحقًا. يفك Keystore مؤقتًا داخل Runner، يبني الحزمة الموقعة من `com.puzzlequest50sols.com`، ويتحقق من `jarsigner` وZIP ويرفع Artifact باسم `PuzzleQuest-Play-Signed-AAB` يحتوي فقط على:
- `PuzzleQuest-Play-v1.2.1-code7-<sha12>.aab` (أو الأرقام التي أدخلتها).
- `SHA256SUMS.txt`.
- `BUILD_INFO.json`.

بعد رفع Artifact تُحذف نسخة Keystore المؤقتة. **لا تحتوي Artifacts على مفتاح التوقيع أو كلمات المرور**.

## 4. رفعه في Google Play Console

بعد نجاح البناء ومراجعة SHA/التوقيع والاختبارات، اذهب إلى Play Console → Testing → Internal testing → Create new release وارفع ملف AAB نفسه (بعد فك ZIP الخاص بـGitHub Artifact). عند أول رفع فعّل Play App Signing واتبع إجراء Google. قارن شهادة Upload Key المعروضة في App Integrity بالبصمة التي عرضتها أداة `keytool` المحلية.

أكمل قبل تقديم الإنتاج: App access / Sign-in details، Content rating، Target audience، Data Safety، سياسة الخصوصية والبيانات الإعلانية، وشرط Closed testing إن انطبق على حساب المطور. لا تعتبر Internal Testing موافقة Production، ولا تعتمد رفع AAB دليلًا على صحة خادم Laravel أو إعلانات SSV أو الإشعارات.

## بوابات قبول غير منجزة بعد
1. إنشاء Upload Key فعليًا داخل جهاز المالك ونسخة احتياطية قابلة للاسترجاع.
2. إدخال Secrets في `play-production` وتفعيل Required reviewers.
3. وصول التعديل إلى الفرع المرجعي المناسب، ثم تشغيل Manual Workflow على SHA المراجع.
4. التأكد من إنشاء AAB حقيقي وفحص توقيعه وSHA-256 وAndroid API.
5. اختبار جهاز فعلي، واستجابة استضافة PuzzleQuest وملفات البازل، والإشعارات والإعلانات إذا فُعّلت.
6. استكمال بيانات Play Console، ورفع أول إصدار إلى Internal testing ثم إجراءات اعتماد Google.

**ممنوع:** نسخ keystore إلى Git أو Artifacts، توقيع Production بمفتاح Debug، تدوير Upload Key لكل إصدار، أو افتراض نجاح فحص لم يُنفذ.
