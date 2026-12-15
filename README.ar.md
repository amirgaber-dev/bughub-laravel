<div dir="rtl">

# amirgaber-dev/bughub-laravel

[English](README.md)

حزمة لارافيل لمنصة BugHub، المنصة المركزية لبلاغات الاختبار. حزمة واحدة تُركَّب في أي مشروع لارافيل وتقدّم:

- **مساران موقّعان**: `POST /bughub/enrich` و`POST /bughub/notify`. التوقيع HMAC على `ts.body` بمفتاح السيرفر، وصلاحيته ±300 ثانية، والردود موقّعة كذلك.
- **إثراء البلاغ**: سطور سجل الخادم الخاصة بالحساب ومعرّفاته، ووقت حدوث المشكلة (`happened_ago`)، وحالة الحساب، وسجل الإشعارات، والطرف الآخر، ولقطات المشروع.
- **سجل الإشعارات**: جدول يُكتب من `BugHub::logPush()` ومن مستمع `NotificationSent/Failed`، ويُحذف ما مضى عليه 3 أيام.
- **أمر `php artisan bughub:setup`**: يكتب `app/BugHub/Accounts.php` وقيم الإعداد وسطر زر الإبلاغ من بطاقة الخادم في المنصة، ثم يتأكد من ربط الحسابات.
- **أمر `php artisan bughub:deployed`**: يوضع في آخر `deploy.sh`، ويرسل إلى المنصة الـ commits منذ آخر رفع.
- **زر الإبلاغ `<x-bughub::widget />`**: يوضع في قالب لوحة التحكم، وهوية المشرف موقّعة من الخادم.
- **صفحة «بلاغات الاختبار»**: تعرض بلاغات هذا المشروع من المنصة (قائمة، وتفاصيل، ورد، وتغيير حالة). مطفأة افتراضيًا.

تعمل مع لارافيل 9 و10 و11 و12 (PHP ≥ 8.0).

## التركيب

</div>

```bash
composer require amirgaber-dev/bughub-laravel:^0.3
php artisan bughub:install
php artisan migrate
```

<div dir="rtl">

لا تزال الحزمة خارج Packagist، فأضف مستودعها إلى `composer.json` قبل `composer require`:

</div>

```bash
composer config repositories.bughub vcs https://github.com/amirgaber-dev/bughub-laravel
```

<div dir="rtl">

- `bughub:install` ينشر ملف الإعدادات، ويتحقق من مفاتيح `.env`، ويطبع ما يلزم إضافته في المشروع.
- `migrate` ينشئ جدولي سجل الإشعارات `bughub_push_log` وسجل الطلبات `bughub_requests`.
- يمكن تشغيل `bughub:install` أكثر من مرة: `--force` يستبدل ملف الإعدادات المنشور، و`--skip-publish` يطبع فقط.

ملف `.env`:

</div>

```
BUGHUB_URL=https://hub.example.com
BUGHUB_PROJECT=my-project
BUGHUB_SERVER_KEY=…
BUGHUB_WIDGET_FLOATING=true
```

<div dir="rtl">

- `BUGHUB_PROJECT`: المعرّف المختصر (slug) للمشروع في المنصة.
- `BUGHUB_SERVER_KEY`: مفتاح سيرفر المشروع، من المنصة › المشروع › المفاتيح.
- `BUGHUB_WIDGET_FLOATING`: زر البلاغ في لوحة التحكم. `true` يجعله عائمًا، و`false` يضعه في مكان الوسم، وبدونه يحدده الوسم.

ثم دع المنصة تكمل الباقي، بعد حفظ بطاقة الخادم (المنصة › ابدأ هنا › بطاقة الخادم › «تعديل الإعداد»):

</div>

```bash
php artisan bughub:setup
```

<div dir="rtl">

- يكتب `app/BugHub/Accounts.php`، ويضبط في `config/bughub.php` قيم `account_resolver` والأجزاء و`widget.guard`.
- يضع `<x-bughub::widget floating />` قبل `</body>` في ملف تخطيط لوحة التحكم، إن كان للمشروع لوحة.
- يقارن كل نوع حساب بموديله، ويقول هل يتطابقان.
- الملف أو القيمة التي كتبتها بنفسك يعرضها عليك قبل أن يستبدلها، و`--force` لا يسأل. شغّله مرة أخرى كلما تغيّرت البطاقة: ما كان صحيحًا يبقى كما هو.

## ربط الحزمة بالمشروع (`config/bughub.php`)

| المفتاح | الواجهة | الوظيفة |
| --- | --- | --- |
| `account_resolver` | `Contracts\AccountResolver` | من رقم الجوال إلى `Account` (المُبلِّغ والطرف الآخر)، ومن الـ model إلى `Account` لسجل الإشعارات |
| `context_providers` | `Contracts\ContextProvider[]` | لقطات المشروع (رحلة، طلب…). `$context->addLogId('trip', 12)` يوسّع البحث في السجل |
| `push_sender` | `Contracts\PushSender` | يرسل رد المنصة أو تغيير الحالة إلى المختبِر كإشعار، ومع `Contracts\DevicePushSender` إلى أجهزته المفعّلة ولو لم يسجّل أحد الدخول |

- **الحساب (`Account`):** يحمل `type` و`id` و`name` و`phone`، ومصفوفة `state` حرة تظهر في البلاغ باسم `reporter_state`.
- **الخصوصية:** أرقام الجوال تُخفى قبل خروجها من الخادم. والأسرار (`password` و`token` و`authorization` و`pin` و`cvv` و`card_number`…) تُحذف من كل شيء.

إذا كان المشروع يسجّل إشعاراته بنفسه، فاستدعِ من هناك:

</div>

```php
BugHub::logPush($account, $type, $platform, 'sent'|'failed', $httpCode, $error);
```

<div dir="rtl">

واجعل `push_log.listen_notifications` بقيمة `false`.

## أدلة للذكاء الاصطناعي: التتبع وسجل الطلبات ومعرّف الإشعار

تُرسل التطبيقات الترويسة `X-BugHub-Trace: <install-id>.<n>` مع كل طلب. الوسيط `bughub.trace` (يُضاف تلقائيًا إلى مجموعة `api`، وإلى `web` بصيغة `bughub.trace:traced` فلا يسجّل فيها إلا الطلبات التي تحمل معرّف تتبّع كطلبات صفحات لوحة التحكم؛ اجعل `bughub.trace.auto` بـ `false` لإضافته بنفسك إلى مساراتك) يقرؤها (حتى 80 حرفًا من `A-Za-z0-9._-`) ويضعها في سياق السجل (`Log::withContext(['bughub_trace' => …])` فيحملها كل سطر سجل في الطلب) ويسجّل الطلب في جدول `bughub_requests` (نفّذ `php artisan migrate`):

- يُسجَّل الطلب إذا حمل معرّف تتبع أو كان له حساب مسجّل الدخول (عبر `identify()` في `AccountResolver`)؛
- الطريقة والمسار مع الاستعلام والحالة والمدة ونصّا الطلب والرد (تُحذف الأسرار بنفس المفاتيح، إلا `code` فلا يُحذف إلا مما يُرسل إلى مسارات الدخول والرمز المؤقت (`otp` و`verify` و`login` و`auth`…)، أما في الردود وبقية الطلبات فهو حقل تحقق أو رمز خطأ؛ وكل نص حتى 4 كيلوبايت، وما كان ملفًا أو ثنائيًا يصير `<binary N bytes>`)؛
- للطلبات **التي لها معرّف تتبع**: حتى 100 استعلام SQL (`sql` و`bindings` مع إخفاء الأسرار `[removed]` وقصّ النصوص إلى 200 و`time_ms` و`connection`) والاستعلامات الفاشلة (`sql` و`error`)؛
- كل استثناء أُبلغ عنه أثناء الطلب: `class` و`message` و`file` و`line` وأول 40 إطارًا في `trace` بصيغة `file:line function`؛
- يبقى آخر 50 سجلًا لكل حساب، وتُحذف السجلات الأقدم من 3 أيام بالأمر `bughub:prune-requests` (مجدول يوميًا).

مفاتيح `bughub.request_log.*`: `enabled` (افتراضيًا `true`)، `table` و`connection`، `keep` (50 لكل حساب)، `days` (3)، `schedule` (`true`).

يُعيد الإثراء هذه السجلات في `server_requests` (حسب `trace_ids` في البلاغ ثم سجلات صاحب البلاغ ضمن نافذة وقته، حتى 50، الأقدم أولًا)، وأسطر السجل كاملة في `server_log_entries` (`at` و`level` و`message` و`context` و`stack_trace` حتى 40 إطارًا و`trace_id`)، ويبقى `server_logs` كما هو.

**معرّف الإشعار.** لتعرف التطبيقات أي إشعار وصلها:

```php
$id = BugHub::newPushId();                                   // ULID
$data['bughub_push_id'] = $id;                               // في بيانات الإشعار
// … الإرسال …
BugHub::logPush($account, $type, $platform, 'sent', 200, null, $id);   // يُرجع معرّف الإشعار (جديدًا إن لم تُعطه)
```

يحمل `recentPushes()` (حقل `pushes` في الإثراء) الحقل `push_id`. ويُرجع للبلاغ إشعارات تشغيل التطبيق الذي أُرسل منه فقط: من 10 دقائق قبل بدء التشغيل (`app_started_at`) حتى وقت البلاغ، بحد أقصى 20، مع الإشعارات التي يذكرها البلاغ بمعرّفها. نفّذ `php artisan migrate` لعمود `push_id` الجديد.

**واجهة على نطاق آخر (CORS).** تطبيق Nuxt أو Next.js أو Vue على نطاق آخر يرسل `X-BugHub-Trace` مع طلبات الـ API،
ويسأل المتصفح أولًا (preflight). تضيف الحزمة `X-BugHub-Trace` إلى `cors.allowed_headers` وحدها إذا لم تكن القائمة
`['*']` (وقيمة لارافيل الافتراضية `['*']` تسمح بها أصلًا)، ويطفئ ذلك `bughub.trace.cors = false`. وبدون الحزمة
السطر في `config/cors.php` هو:

```php
'allowed_headers' => ['Content-Type', 'Accept', 'Authorization', 'X-BugHub-Trace'],
```

## الأخطاء التلقائية

كل خطأ غير متوقع يسجّله التطبيق (لا 404 ولا أخطاء التحقق ولا غياب الدخول) يصل إلى المنصة وحده، من الصفحات والـ API والـ jobs والأوامر والمجدول. يصبح بلاغًا واحدًا لكل خطأ في مكانه، ويزيد عدده عند تكراره، ويُفتح من جديد إن كان قد أُصلح.

- **ما يُرسل:** الخطأ ومكانه في الكود و40 سطرًا من التتبع، والطلب، ونوع الحساب ومعرّفه، والاستعلام الفاشل، والـ commit، بعد حذف الأسرار.
- **متى:** بعد الرد على المستخدم، وبحد أقصى في الدقيقة، ولا يُبلّغ عن أخطائه هو.
- **إيقافه:** `BUGHUB_EXCEPTIONS=false` هنا، وللمشروع مفتاح في المنصة.
- **صفحات 5xx:** يظهر فيها زر الإبلاغ لمن يظهر له الزر في اللوحة، ويحمل البلاغ الخطأ نفسه.

## الرفع على الخادم

</div>

```bash
php artisan bughub:deployed
```

<div dir="rtl">

- **مكانه:** في آخر `deploy.sh`، ولا يُفشل الرفع أبدًا.
- **آخر sha:** يُحفظ في `storage/app/bughub/last-deployed-sha`. إذا فشل الاتصال، يُعاد إرسال النطاق نفسه في المرة القادمة.
- **الجزء:** يحدّده `bughub.deploy.part`، والافتراضي `backend`، ويجب أن يكون بوضع `deploy` في المنصة.

## زر الإبلاغ

</div>

```blade
{{-- before </body>: a floating button --}}
<x-bughub::widget floating />

{{-- or inside your header: the button, right there --}}
<x-bughub::widget />
```

<div dir="rtl">

- **متى يظهر:** فقط في متصفح فعّله مختبِر من دعوته (المنصة › المختبرون › رابط الدعوة أو رمزها)، ومع مشرف مسجّل الدخول، من الـ guard المحدد في `bughub.widget.guard` أو من `BugHub::identityUsing(fn () => [...])`. لا يرى بقية المشرفين شيئًا. أضف لوحة التحكم إلى «التطبيقات والمواقع» في صفحة المشروع في المنصة لتظهر في الدعوة.
- **إطفاؤه:** `BUGHUB_WIDGET=false`، أو `BugHub::showWidgetUsing(fn () => …)`.
- **ما يفعله:** يعرض زر البلاغ ويحمّل مكتبة الويب ([bughub-web](https://github.com/amirgaber-dev/bughub-web)) بهوية المشرف **موقّعة هنا بمفتاح السيرفر**، فلا تحمل الصفحة مفتاح التطبيقات، ويُنسب البلاغ إلى المختبِر ومعه اسم المشرف المسجّل. وتسجّل المكتبة أخطاء الصفحة، والطلبات الفاشلة مع ردودها، والخطوات (تغيّر الصفحات والضغطات)، ولقطة للصفحة عند طلبها، ومعها درج المسودة وتسجيل الشاشة ولصق الصور و«بلاغاتي».
- **إعداداته (`bughub.widget.*`):** `script` رابط المكتبة (افتراضيًا ملف jsDelivr للإصدار v0.2.0، أو `BUGHUB_WIDGET_SCRIPT`، أو مسار على المنصة)؛ `part` و`variant` (افتراضيًا `dashboard`)؛ `floating` للزر العائم بدل زر الوسم (`BUGHUB_WIDGET_FLOATING`، وقيمته أولى من الوسم)؛ `label` نص الزر (`BUGHUB_WIDGET_LABEL`)؛ `primary` لون المكتبة (`BUGHUB_WIDGET_PRIMARY`، افتراضيًا لون الصفحة)؛ `button` (`BUGHUB_WIDGET_BUTTON`) بـ `false` إذا كان في القالب عنصر خاص عليه `data-bughub-open`؛ `commit` الـ commit الذي يعمل عليه السيرفر (افتراضيًا آخر sha من `bughub:deployed`، وإلا HEAD)؛ `version` رقم الإصدار الظاهر في البلاغ؛ `trace_urls` عناوين واجهات API على نطاقات أخرى تُضاف لطلباتها ترويسة `X-BugHub-Trace` (طلبات نطاق الصفحة نفسها تأخذها دائمًا)، ويجب أن تسمح CORS عندها بهذه الترويسة.
- **اسم الشاشة في البلاغ:** يأخذه الـ widget من الكود: اسم المسار ودالة المتحكّم وملفه، مثل `HomeController@dashboard (admin.dashboard)`.
- **سياسة CSP صارمة:** مع `Vite::useCspNonce()` (nonce لارافيل) يضع الـ widget الـ nonce على `<style>` وعلى وسمي
  `<script>`، بلا أي خاصية `style`، ويطلب من المكتبة العمل بلا أي تنسيق داخلي (`strict_csp`). وتحتاج السياسة المنصة
  في `connect-src` و`img-src` و`media-src`، و`data:`/`blob:` في `img-src`، ومصدر المكتبة (jsDelivr افتراضيًا) في
  `script-src`؛ انظر README مكتبة الويب، «سياسة أمان محتوى صارمة».
- **التوقيع:** يجب أن تعرف المنصة مفتاح السيرفر نفسه (`BUGHUB_SERVER_KEY`)، والتوقيع صالح لمدة `BUGHUB_IDENTITY_TTL` في المنصة (12 ساعة افتراضيًا).

## صفحة «بلاغات الاختبار»

- **تشغيلها:** مطفأة افتراضيًا. تُشغَّل بـ `BUGHUB_PAGE=true`، أو بـ `BugHub::pageEnabledUsing(fn () => SiteSetting::…)` لربطها بزر في لوحة التحكم.
- **الصلاحية:** صلاحية Gate (`page.ability`)، و/أو `BugHub::authorizePageUsing(fn ($request) => …)`.
- **المسارات الافتراضية:** على `/bughub-reports` (`bughub.index|show|reply|status`) مع `page.middleware`، وتُعرض داخل `page.layout` / `page.section`.
- **الشكل:** واحد في كل مشروع، بملف CSS خاص بالحزمة لا يؤثر في بقية اللوحة، مع الوضعين الفاتح والداكن.

المشروع الذي له مجموعة مسارات وصلاحيات خاصة بلوحة التحكم يضبط `'auto_register' => false`، ويستدعي داخل مجموعته:

</div>

```php
BugHub::pageRoutes(['prefix' => 'bughub-reports']);   // صلاحية كل مسار: config page.route_actions
```

<div dir="rtl">

## الاختبارات

</div>

```bash
./scripts/test-matrix.sh     # Laravel 9 (testbench 7) و Laravel 12 (testbench 10)
```

<div dir="rtl">

## الترخيص

MIT. انظر [LICENSE](LICENSE).

</div>
