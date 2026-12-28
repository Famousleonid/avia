# Brief For Android Client (Lipikhin/avia-android)

## Цель

Сделать нативный Android-клиент, который повторяет текущее mobile web поведение Laravel-приложения — тот же паритет, который уже зафиксирован для iOS.

Это не greenfield UX. Важно не «сделать красивее по Material», а не сломать существующую роль-логику, меню, draft flow, material flow, paint/machining сценарии и legacy formatting.

## Source Of Truth

Порядок приоритета:

1. Полное ТЗ (платформо-нейтральное): `docs/mobile-native-tz.md`
2. Поведение клиента, нюансы флоу и анти-паттерны: `docs/mobile-native-xcode-brief.md` — **читать целиком**; всё, что там сказано про экраны, применимо к Android 1:1, меняется только базовый префикс API (см. ниже)
3. Ответы по контракту API: `docs/laravel-api-answers-for-ios.md`
4. Серверный код: `routes/api.php`, `app/Http/Controllers/Api/Mobile/MobileApiController.php`, `app/Http/Controllers/Api/Android/AndroidApiController.php`
5. Web mobile эталон по визуалу: `resources/views/auth/login.blade.php`, `resources/views/mobile/master.blade.php`, `resources/views/components/mobile-menu.blade.php`, `resources/views/mobile/pages/*.blade.php`

## Android-контур API

Базовый префикс: **`/api/android/*`** (не `/api/mobile/*` — тот принадлежит iOS).

Карта маршрутов идентична iOS-контуру (оба регистрируются одним общим списком в `routes/api.php`). Обработчик — `AndroidApiController extends MobileApiController`: наследует все эндпоинты, переопределены только:

- `GET /api/android/public/app-config` — в `data.app` добавлено:
  - `platform: "android"`
  - `android: { min_sdk: 26, dynamic_color: false }` — брендовая палитра важнее Material You; dynamic color не включать
- `POST /api/android/auth/login` — `device_name` по умолчанию `"Android device"`; токен помечается `platform = 'android'` на сервере

Всё остальное (payload'ы, навигация, экраны, медиа) — байт-в-байт как у iOS.

## Стек

- Kotlin, Jetpack Compose, minSdk 26, targetSdk — актуальный
- Сеть: Retrofit + OkHttp, kotlinx-serialization (envelope см. ниже)
- DI: Hilt
- Токен: DataStore + EncryptedSharedPreferences (persist по политике Remember Me)
- Картинки: Coil c OkHttp-клиентом, у которого interceptor добавляет `Authorization: Bearer <token>` — media-эндпоинты (`/media/{id}/thumb`, `/media/{id}/file`) закрыты токеном
- Камера/фото: CameraX (или system picker) → upload по `photo_upload` политике из bootstrap (`queue_on_client: true`, `delete_local_after_success: true`)
- Навигация: Navigation Compose; структура shell — server-driven из `bootstrap.navigation`

## Envelope контракт

Каждый ответ:

```json
// success
{ "ok": true,  "data": {...}, "meta": {}, "message": null }
// error
{ "ok": false, "message": "...", "errors": { "field": ["..."] } }
```

- `401` на любом защищённом эндпоинте → сбросить токен → экран login (не бесконечный retry)
- `422` — валидация, показывать `errors` по полям

## App Launch Flow

1. Cold start → `GET /api/android/public/app-config` → splash/login shell по metadata
2. `POST /api/android/auth/login` → сохранить bearer token
3. `GET /api/android/bootstrap` → app shell: `menu_mode`, `available_menu_modes`, `navigation.top_menu*`, `screens`, `display_date_format`, `media_groups`
4. Меню и доступные секции строить ТОЛЬКО из `bootstrap.navigation` — не хардкодить по ролям

Remember Me: чисто клиентская политика хранения токена (`remember_me_mode = client_token_persistence`). Forgot password: web handoff по `forgot_password_url`, свой native flow не придумывать.

## Экраны v1 (паритет с mobile web)

| Экран (blade-эталон в `mobile/pages/`) | Эндпоинты |
|---|---|
| Login (`auth/login.blade.php`) | `public/app-config`, `auth/login` |
| Workorders list (`index`) | `GET /workorders` |
| Workorder detail (`show`) | `GET /workorders/{id}`, `PATCH .../storage`, `PATCH .../arrival-box`, `GET/POST/DELETE .../media` |
| Components / TDR (`components`) | `GET/POST .../components`, `PATCH /components/{id}`, `POST /components/{id}/photo`, `POST .../component-attachments`, `PATCH/DELETE /component-attachments/{tdr}` |
| Processes (`process`) | `GET .../processes`, `PATCH /tdr-processes/{id}/dates` |
| Tasks (`tasks`) | `GET .../tasks`, `PUT .../tasks/{task}/dates` |
| Materials (`materials`) | `GET /materials`, `PATCH /materials/{id}` |
| Paint (`paint`) | `GET /paint`, `POST /paint/lost`, `DELETE /paint/lost/{id}`, `POST /paint/messages` |
| Machining list (`machining`) | `GET /machining` |
| Machining WO (`machining-workorder`) | `GET /machining/workorders/{id}`, `PATCH /machining/steps/{id}` |
| Machining photos (`machining-workorder-photos`) | `GET/POST .../photos`, `DELETE .../media/{media}` |
| Machining PDFs (`machining-workorder-pdfs`) | `GET .../pdfs`, `POST .../doc-pdfs` |
| Draft create (`createdraft`) | `GET /draft/options`, `POST /drafts`, `POST /draft-units` |
| Draft view (`showdraft`) | из `GET /workorders` (драфты) |
| Profile (`profile`) | `GET/PUT /profile`, `POST /profile/password`, `auth/logout` |

Порядок реализации (по ценности): Login+Profile → Workorders+media → Tasks/Processes → Components+TDR → Materials → Paint → Machining → Drafts.

## Анти-паттерны (те же, что для iOS)

- НЕ проектировать «по ощущениям» — собирать по API metadata и blade-поведению
- НЕ хардкодить верхнее меню по роли — только `bootstrap.navigation`
- НЕ нормализовать даты «как правильнее» — использовать `display_date_format` (`dd/mmm/yyyy`)
- НЕ расширять draft UI до всех backend-полей, которых нет в mobile web
- НЕ включать Material You dynamic color — палитра из `app-config`

## Чего в v1 НЕТ (сознательно)

- Push-уведомлений (нет и в API; этап 7 — FCM для обеих платформ)
- Measurements/Dimensions (в mobile API отсутствуют)
- Офлайн-режима (`bootstrap.offline_mode = false`)

## Репозиторий и дистрибуция

- Код клиента: **github.com/Lipikhin/avia-android** (Laravel-репо не трогается)
- Сборка: Gradle CLI; подпись — keystore в секретах, не в репо
- Распространение: Play Console internal testing track или прямой APK сотрудникам

## Feature Matrix

Паритет iOS/Android — в `docs/mobile-feature-matrix.md`. Каждый коммит с новой фичей клиента или изменением контракта обновляет соответствующую строку матрицы в том же коммите.

## Обновление Log Card / фото — 29/Oct/2026

Для обоих контуров добавлены защищённые маршруты:

- `GET /workorders/{id}/log-card/draft` → `data.draft`: null либо `{version:1, rows:[...]}`.
- `PUT /workorders/{id}/log-card/draft`, body `{value: <draft-or-null>}`. Явный JSON null удаляет черновик. Scope и key сервер задаёт сам: `mobile.log-card.draft` / `wo:<id>`, user_id только текущего пользователя. Формат rows совместим с PWA: `key`, `included`, `componentId`, `serial`, `assemblies:[{componentId,value}]`. Null/пустое value сборки означает явный No ASSY, а отсутствие записи сборки — ещё не сделанный выбор/default. Не подменять исчезнувшую деталь первым вариантом.
- `POST /workorders/{id}/log-card/photo`, multipart `photo`, `recognize`, `expected_part_number?`, `row_index?`. При recognize=1 возвращается `data.recognition` (P/N и S/N), `recognition_error`, `pending_confirmation=true`; фото не записывается. После явного Confirm повторно передать тот же локальный файл с recognize=0: только этот вызов сохраняет Logs WO. Ошибка сохраняет локальный кадр. Портрет проверяется до OCR/записи. Авторизация token + разрешённая роль, проверка WO и read-only Log Card.

Читать `assy_groups`, `available_manuals`, `assembly_choices` и template отдельных manuals через query `manual_id`. Для создания экземпляров Qty>1 обязательны `unit_index` и собственные S/N/ASSY; `units_assy` передаётся строкой. Новое создание без допустимого номера экземпляра сервер отклоняет 422, чтобы не сохранять неоднозначные дубликаты. Старые карты чтением не переписываются.

`PATCH /log-card/{card}/rows/{index}/assembly` дополнительно принимает `assy_selection_explicit=true` и `assy_option_id` (null/отсутствует = No ASSY). Сервер проверяет собственные доступные Part Group options детали; изменение не затрагивает соседний экземпляр. Legacy `component_assembly_id` сохраняет прежнее поведение. GET карты дополнительно отдаёт `assembly_choices`, `assy_option_id`, `assy_selection_explicit`, `unit_index`.

На клиенте: пустой начальный состав, Add/Deselect >=48dp, вариант >=64dp, S/N и Photo + read >=52dp. Черновик записывается последовательно в БД, навигация ждёт запись; локальный SavedStateHandle сохраняет незавершённое состояние при пересоздании Activity. Не закрывать preview до подтверждённого сохранения; отмена пересъёмки оставляет старый кадр. Проверять EXIF и реальные размеры файла, без поворота/обрезания портрета ради обхода. В landscape WO список групп прокручивается слева, отдельная камера с выбранной категорией остаётся справа.

### Уточнение после Android runtime — 30/Oct/2026

Пустой `draft.rows[].serial` Laravel может вернуть как JSON null, в том числе у невключённых строк. Android читает его как пустой S/N через отдельный serializer этого поля. Значение `assemblies[].value=null` сохраняет самостоятельный смысл явного No ASSY; глобальную замену всех null не применять.

Оба native upload endpoint (`POST …/media`, `POST …/log-card/photo`) дополнительно принимают необязательный multipart `upload_id`: 64 строчных hex-символа. Android вычисляет его из пути исходного кадра и его байтов; подготовленная копия и каждая повторная попытка не создают новый ID. Новый снимок получает другой ID. С `upload_id` обычный WO upload принимает ровно одно фото.

Сервер ограничивает ключ текущим пользователем, WO, коллекцией и контекстом строки Log Card. Внутри существующей блокировки WO `WorkorderPhotoStorageService` возвращает уже сохранённое media без нового файла/номера; несовпадение байтов под прежним ключом отклоняется 409. В Log Card recognize=1 по-прежнему не сохраняет фото; защита повтора применяется только при Confirm. Клиенты без `upload_id` сохраняют прежний контракт. Миграция не требуется.

Полноэкранные native фото-dialog используют общий `FullScreenPhotoDialog`: обычное измерение окна (`usePlatformDefaultWidth=true`) с явными `MATCH_PARENT` для ширины/высоты, `decorFitsSystemWindows=false` и собственным `safeDrawingPadding` содержимого. В Compose 1.7.3 ветка `usePlatformDefaultWidth=false` измеряет по `Configuration.screenHeightDp` и затем принудительно задаёт размер окну: на API35 запрошенные 1600px попадали в frame1516px. Одного переключения `decorFitsSystemWindows` недостаточно. Общий контейнер применяется к preview, подтверждению P/N/S/N и карусели сохранённых фото. Проверять оба направления поворота, все границы изображения и видимость Close при открытой клавиатуре в подтверждении P/N/S/N.


## Серверная готовность Android 0.9.1(10) — 02/Nov/2026

Локальный аудит завершён. Все 49 Retrofit-запросов текущего Android сопоставлены с фактически зарегистрированными Laravel-маршрутами; multipart POST профиля использует прежний _method=PUT. Три новых метода draft/photo зарегистрированы в обоих контурах /api/android и /api/mobile, с bearer-авторизацией и mobile.log-card.role. Android наследует общую реализацию; изменения общего контроллера и media-service затрагивают также mobile API/PWA.

Проверены 64 разных сценария, 638 assertions: исходный прогон 58 тестов дал 57 успешных и одно устаревшее ожидание; адресный повтор исправленного Draft-теста и шести новых legacy/lock-проверок дал 7/7. Описание API Draft сохраняется в WO, а имя общего каталожного Unit не меняется. Изменено только ожидание теста, storeDraft идентичен Git HEAD. Код приложения в этом аудите не менялся. Дополнительные случаи проверили оба API-контура: прежний payload Qty=1, отказ Qty>1 без идентичности и блокировку нового photo endpoint после Post Disassembly inspection.

Тестирование изолировано: локальный MySQL OSPanel/127.0.0.1:3306, отдельная aviatechnik_testing_android_20261102_qa1, отдельные media/views/uploads. Канонические тесты запускаются из ignored копий, где заменены только имя testing-БД и fixture-пути; добавлены запреты внешних HTTP/jobs. Приложение и его routes/services/models берутся из этого checkout. Исходный тестовый bootstrap выполняет migrate:fresh, поэтому его принудительное имя БД заменено только в ignored копии, а фактическая загрузка этой копии проверяется Reflection до запуска. Адресный повтор использует ту же собственную схему после подтверждения отсутствия pending migrations. Общая aviatechnik_testing и прежние recovery-артефакты сохраняются отдельно; сверка снимков записана в итоговом JSON. Внешний OCR, архивный мост, production и фактический APK из Play/code9 не использовались.

### Граница обратной совместимости

| Операция | Результат |
|---|---|
| Прежние маршруты и базовые поля ответов | Не удалены; текущий Android игнорирует неизвестные JSON-поля |
| Фото без upload_id | Сохраняют прежний контракт; защита от повторного commit действует при переданном ключе |
| Log Card create с Qty=1 и старым payload | Работает в обоих API-контурах |
| Log Card create с Qty>1 без unit_index | HTTP422, карта не создаётся; нужен новый клиент с раздельными экземплярами |
| Чтение существующей карты | Существующие карты чтением не переписываются; полная замена карты старым клиентом отдельно не проверялась |
| Фото после блокировки Post Disassembly | HTTP423 без записи/запроса OCR для обычного Technician |

Полную совместимость старых клиентов заявлять нельзя: исторический DTO создания не передавал unit_index. Защиту от неоднозначных экземпляров не отключать ради старого payload. При переносе серверной версии предусмотреть обновление клиентов для сценариев Qty>1; те же требования касаются старых клиентов общего /api/mobile. Бинарный runtime Play/code9 этим аудитом не покрыт.

### План переноса серверной части

Только после отдельного согласования переноса и проверки целевого сервера:

| Каталог верхнего уровня | Назначение |
|---|---|
| /app | Draft/photo API, явный No ASSY, раздельные Unit, idempotency и освобождение временных нормализованных фото |
| /routes | Защищённые GET/PUT draft и POST photo для обоих API-контуров |
| /public | Исправление восстановления null/пустой ASSY в PWA |

Текущая Blade-страница уже добавляет filemtime к URL JS, поэтому для этого JS-исправления отдельная правка шаблона не нужна. Новых migrations/Composer-зависимостей в мобильном diff нет. Не переносить test/runtime/credentials/signing-файлы. Не объединять с посторонними незавершёнными правками.

Перед переносом требуется отдельно проверить схему целевого сервера: user_ui_settings (JSON value и unique user_id/scope/key), workorder_media_sequences (unique WO/collection), media.custom_properties, log_cards.component_data, компоненты/Part Groups и coverage.choice_slot, workorder_assy_configuration_choices, process_names.identity_name, manuals.log_card_order. Эти предпосылки подтверждены только локально, с 298 применёнными миграциями и без pending. Если целевая схема отстаёт, сначала подготовить отдельный проверенный план схемы; не выполнять автоматически общий migrate. Состояние route/config/view cache на целевом сервере также не проверялось; никакого удалённого cache clear или deploy здесь не было.

Порядок выпуска: согласовать серверный перенос и обновление старых клиентов для Qty>1 → после переноса проверить API/No ASSY/фото без дублей → сверить upload certificate AAB с Play Console → внутренний тест code10 на реальном Android (поворот, камера/EXIF/OCR, Confirm, draft и recovery). До готовности серверного API телефон проверять на локальном стенде. AAB 0.9.1(10), собранный ранее, не пересобирался: Android-исходники в этом аудите не менялись.

Артефакты ignored: storage/app/codex/android-server-readiness-20261102/server-readiness.json, runtime-audit.json, junit.xml, junit-focused.xml, draft-baseline-proof.json, schema-ready.json и снимки общей testing-БД. Итоговый JSON содержит финальную сверку и очистку временной БД. Коммитов, push, production-доступа и публикации нет.

## Повторная локальная сверка после Git — 02/Nov/2026, Laravel 670db432

Пользователь обновил только Git, свежая копия production-БД не предоставлена. Эта проверка относится к текущему checkout и локальному MySQL; production не подключался. Выводы предыдущей серверной сверки на 41dcf1d1 сохраняются как исторические.

Подтверждены 49/49 маршрутов текущего Android, 67/67 тестов и 652 assertions одним последовательным прогоном. Включены AndroidApi/MobileApi, NativeParity, PhotoRetry, LogCardWeb, LandscapePhoto, LegacyContract и три новых случая WorkorderStdApplicability. Проверены явный No ASSY, раздельные unit_index/S/N, общий серверный черновик, подтверждение фото, запрет portrait, повтор без дублей и права/блокировки. Это API/рендер-тесты; физический поворот и камера заново не проверялись.

Отдельная временная БД aviatechnik_testing_android_refresh_20261102_qa1 успешно создана с нуля: 299 миграций, 131 таблица, pending=0. Требуемые мобильные поля присутствуют. Общая aviatechnik_testing сохранена: контрольные SQL-снимки до/после совпали побайтно по размеру/SHA256. Метаданные основной локальной avia также совпали до/после.

Основная локальная avia пока НЕ готова: 117 таблиц, 278 записей migration history, 30 файлов миграций отсутствуют в этой истории (это сравнение имён, а не простая разность счётчиков). Фактически отсутствуют workorder_media_sequences, workorder_assy_configuration_choices, manual_part_group_coverages.choice_slot, process_names.identity_name и manuals.log_card_order, включая необходимые уникальные индексы двух отсутствующих таблиц. Поэтому обновление Git само по себе не устраняет ошибки фото/Processes/Log Card на основной локальной БД. Полный перечень pending и метаданные находятся в ignored local-schema-before.json. Миграции основной базы не запускались.

В новом Git добавлена 2026_10_30_120000_create_manual_bushing_guides (три таблицы справочника), а также серверная логика исключения пустых/ignored STD из QA, последовательности, напоминаний и прогноза. Три новых STD-теста прошли. Android Processes по-прежнему возвращает исторические TDR-процессы без нового признака N/A; полный перенос настольного QA/STD интерфейса не заявляется. Изменений mobile API в новом commit нет; пять файлов прежних мобильных исправлений совпали с резервной копией перед Git. Прежняя таблица переноса /app, /routes, /public относится только к мобильному diff на 41dcf1d1, а не ко всему новому обновлению AVIA со своими views, assets и миграцией.

Все 56 Kotlin-файлов, состав исходников и SHA256 подписанных APK/AAB совпали с ранее проверенной сборкой 0.9.1(10); пересборка не требуется по результатам этой проверки. Граница старого клиента сохранена: Qty>1 без unit_index отклоняется HTTP422 без создания карты. Реальный Play/code9, подпись upload certificate в Console и целевая production-схема здесь не проверены.

Следующий локальный этап: сохранить резервную копию avia и проверить обновление её отдельной копии с существующими данными; затем согласовать применение нужных миграций к основной локальной базе. Успешный migrate:fresh во временной БД не доказывает безопасный upgrade существующих данных. Для сравнения с production нужна актуальная выгрузка её структуры/истории миграций либо свежая копия БД; Git её не заменяет.

Доказательства: storage/app/codex/android-local-refresh-20261102/server-readiness.json, junit.xml, runtime-audit.json, schema-ready.json, local-schema-before.json, local-schema-after.json и cleanup.json. Собственная временная БД удалена после успешной сверки, созданные media и журналы остаются локальными ignored артефактами. Код приложения/Android в этом аудите не менялся; обновлены результаты в документации.

## Обновление основной локальной avia и Android UI — 02/Nov/2026

По явному разрешению пользователя обновлена именно основная локальная `avia` на loopback MySQL, без отдельной БД и без production-доступа. Проверен SHA256 полного резервного SQL из `codex-db-backups/avia-local-20261102T194622Z`; резервные ветки исходников AVIA и Android сохранены в предыдущем этапе. `migrate:fresh`, rollback, импорт дампа и удалённые операции не запускались.

Перед миграциями штатный `part-groups:retire-legacy` обнаружил 50 неперенесённых значений. Read-only аудит прошёл без конфликтов; штатное применение с отдельным JSON-бэкапом создало 15 групп, добавило 42 варианта/покрытия, оставило 3 автоматических семейства IPL и очистило связь у 2 архивных деталей без создания для них групп. Исходные детали, WO, TDR, карты и фото не удалялись. После этого выполнены все 30 ожидавших миграций: pending=0, 132 таблицы. В migration history 308 записей против 299 файлов текущего checkout; исторические/повторные записи не удалялись.

Появились необходимые поля/таблицы и уникальные индексы фото, ASSY, process identity и порядка Log Card. Заполнены identity 42 процессов. Предусмотренная миграция очистила `mains.user_id` у 403 строк без обеих дат, количества строк сохранились. Все контрольные количества бизнес-записей совпали до/после миграций; после удаления своих QA-данных совпали вновь. Итоговые Part Groups: 18 групп, 45 вариантов, 51 покрытие.

Особенность старой схемы: `user_ui_settings.value`, `media.custom_properties` и `log_cards.component_data` имеют LONGTEXT с включёнными CHECK `JSON_VALID`, а не нативный MySQL DATA_TYPE=json. Невалидных значений 0, JSON-операции/сохранение/чтение реально прошли. Для аудита совместимости проверять не только название типа, но и enforced CHECK, валидность данных и фактический round-trip; не выполнять лишний ALTER только из-за названия LONGTEXT. В `component_data` также есть строка заголовка manual: при подсчёте деталей декодировать JSON и считать строки с component_id отдельно от row_type=manual.

Android 0.9.1(10) проверен на собственном read-only AVD `avia` через ADB/UI Automator. Все 56 Kotlin-файлов совпали с ранее проверенной сборкой, 49/49 Retrofit-запросов имеют маршруты в фактически загруженном приложении. PHPUnit на основной базе не запускался: его штатный bootstrap использует migrate:fresh. Ранее пройденные 67 тестов / 652 assertions относятся к отдельному прошлому прогону; этот этап — реальные HTTP и UI-проверки на основной avia.

| Сценарий | Результат |
|---|---|
| WO landscape | Слева прокручиваемые категории, справа отдельная панель выбранной категории и Take photo; поворот в обе стороны выполнен |
| WO фото | Снимок камеры эмулятора сохранился в превью после поворота; до Save photo медиа не было, после Save ровно один снимок Machining |
| Черновик Log Card | Восстановлены No ASSY и два экземпляра; правка S/N первого сохранилась, S/N и ASSY второго не изменились после поворота |
| Фото Log Card | Превью и поля подтверждения доступны в landscape; до Confirm записи нет, после Confirm один снимок logs и только выбранный S/N обновлён |
| Создание Log Card | Через Android создана карта с 3 строками деталей и 1 заголовком manual; явный No ASSY, unit_index 1/2, выбранная ASSY второго и все S/N сохранены |
| Уведомления | Штатный запрос в приложении сохранён; по уточнению пользователя разрешение в QA-эмуляторе включено через ADB, проверено POST_NOTIFICATIONS granted=true |

Стенд испытывал системные ANR и тайм-ауты первоначальных запросов. Запоздалый запрос уведомлений также блокировал автоматизацию. После обработки системных окон и снижения фоновой нагрузки только в read-only AVD сценарии пройдены; повтор Read photo использовал прежнее превью без потери кадра/дублирования записи. Не считать это доказательством производительности телефона. Камера была эмулированной, P/N/S/N подтверждались вручную; внешний OCR, реальный телефон и доставка push не проверялись. Production не подключался.

Свой QA-WO990102, его карту, 2 media-записи, пользователя, manual/unit/Parts и связанные настройки удалили после сохранения доказательств. Все контрольные количества совпали с состоянием после миграций. Исходные рабочие WO не редактировались. Свой AVD и PHP-сервер остановлены, MySQL не останавливался. Скриншоты, отдельные тестовые файлы, HTTP-журнал и `verification.json` находятся в ignored `storage/app/codex/android-local-upgrade-20261102/`. Код приложения и Android в этом этапе не менялся.

## HTTP только для debug и release на локальном HTTPS — 03/Nov/2026

В каноническом Android checkout и build mirror изменены только main/debug manifests: по умолчанию `android:usesCleartextTraffic="false"`, debug явно переопределяет на true через `tools:replace`. Существующий debug OCR receiver сохранён; в release его нет. Все 56 Kotlin-файлов остались прежними. Gradle-конфигурация канонического checkout не менялась.

Для реального UI-прогона собран отдельный release APK с теми же R8/resource shrinking, подписью и `debuggable=false`, но с `https://127.0.0.1:8443/api/android/`. HTTP запрещён и в этом варианте. Доверие отдельному локальному CA добавлялось только временным overlay в ignored build mirror; принятие любых сертификатов/отключение hostname verification не использовались. HTTPS-прокси направлял запросы исключительно на loopback PHP/основную `avia`. Запрос с CA прошёл, без CA сертификат отклонён. В итоговом AAB тестовый CA, networkSecurityConfig и локальные URL отсутствуют. При проверке CA после resource shrinking сверять содержимое, поскольку оптимизатор может переименовать файл.

Для QA release и итогового release отдельно пройдено по 45 JVM/R8-проверок; это один набор сценариев в двух конфигурациях. Итоговый lint без Error/Fatal, подписи APK/AAB проверены, upload certificate тот же, выравнивание APK/ELF и BundleConfig PAGE_ALIGNMENT_16K подтверждены. Фактический установленный пакет проверен через PackageManager: 0.9.1(10), DEBUGGABLE отсутствует. `run-as`/приватные файлы приложения для UI-доказательств не использовались.

На read-only AVD через UI Automator пройдены WO landscape и фото с сохранением превью при повороте, No ASSY и независимые S/N двух экземпляров, фото Log Card только после Confirm, создание и чтение карты в portrait/landscape. До подтверждений медиа не записывались; после них по одному снимку Machining/logs. Сохранены три строки деталей и заголовок manual. После создания выбран All3 и визуально проверены сохранённые S/N; Empty0 штатно показывает пустой список заполненной карты. Штатный запрос уведомлений наблюдался и подтверждён действием Allow, POST_NOTIFICATIONS granted=true. Один системный ANR на загрузке стенда обработан через Wait; выводов о производительности телефона не делать.

Свои записи QA-WO990103 удалены после проверки, контрольные количества основной avia восстановлены. Копия БД не создавалась, миграции не запускались. Свой AVD, PHP-сервер и TLS-прокси остановлены; MySQL не останавливался. Production не подключался. Внешний OCR/реальные шильдики, физический телефон, доставка push и обновление через Play не проверялись. Неизменённый production AAB не запускался: функциональный прогон относится к оптимизированному release с локальными URL/CA, а итоговый артефакт проверен статически и JVM/R8-тестами.

Новый артефакт для последующей загрузки: ignored `storage/app/codex/android-http-release-20261103/avia-0.9.1-10-release.aab`, SHA256 `eff6f123041c94c0babb06bcfd66a03ef5a823e3055fc45c1c95808f8352c94c`. Он заменяет прежний AAB с разрешённым HTTP; старый файл сохранён как исторический. Локальный `avia-0.9.1-10-local-release.apk` не предназначен для Google Play. Все доказательства — `verification.json`, `production-artifacts.json`, `actual-package-verification.json`, screenshots и HTTPS-журнал в том же каталоге; актуальный указатель — `storage/app/codex/android-release-latest.json`. Сверка upload certificate завершена ниже; готовность production API и загрузка в Play остаются отдельными этапами.

## Сертификат загрузки сверен с Google Play Console — 03/Nov/2026

Для Aviatechnik (`com.aviatechnik.android`) в Google Play Console → App signing → Upload key скопирован SHA-256 сертификата: `64:6F:D9:18:09:D3:61:A9:9D:F3:E5:AD:D1:4F:EF:D3:F9:92:04:E6:C1:C8:2E:7A:1A:B1:64:D0:78:AB:7C:20`. Он полностью совпадает с сертификатом подписанта итогового AAB 0.9.1(10), SHA256 файла `eff6f123041c94c0babb06bcfd66a03ef5a823e3055fc45c1c95808f8352c94c`. Подпись повторно проверена локально: 453 подписанные payload-записи. Сравнивался именно Upload key; сертификаты App signing key для распространяемых APK имеют другое назначение.

Результат и адрес страницы Console сохранены в ignored `storage/app/codex/android-http-release-20261103/play-upload-certificate-verification-20261103.json`; актуальные JSON-указатели отмечают завершённую сверку. При автоматизации Console результат копирования следует читать после подтверждения `Copied to clipboard`: немедленное чтение может вернуть прежний или пустой буфер. AAB не загружался, ключи/настройки/треки не менялись, production-сервер не подключался. Совпадение сертификата закрывает только эту проверку и не подтверждает готовность production API, доставку push или обновление 9→10 через Play.

## Дополнительный аудит перед Google Play — 03/Nov/2026

Только чтением Console подтверждены 10 actioned declarations и отсутствие Need attention. Это не подтверждает полноту ответов: в Data safety выбраны только Email address и Photos, но Device or other IDs, App info and performance и App activity не выбраны. В приложении есть Firebase Messaging/Installations, bundled ML Kit OCR и редактирование профиля с name/phone/birthday/stamp/team. Перед распространением сверить и отдельно согласовать ответы для идентификаторов установки, диагностики/метрик SDK и фактически отправляемых полей профиля; существующую декларацию не считать готовой только из-за отсутствия предупреждения Console. Данные SDK учитывать даже без CAMERA/READ_MEDIA/AD_ID permissions. Основания: [Firebase data disclosure](https://firebase.google.com/docs/android/play-data-disclosure), [ML Kit data disclosure](https://developers.google.com/ml-kit/android-data-disclosure), [типы Data safety](https://support.google.com/googleplay/android-developer/answer/10787469). Наличие сервиса-процессора само по себе не определяет флаг Shared: отдельно проверить применимые исключения и фактическую обработку.

В Sign in details уже есть запись Google Review; её значения не извлекались и не выводились, вход на production не выполнялся. Для ревью нужен действующий доступ к безопасному тестовому WO на готовом сервере. Учётные записи создаются вне приложения как enterprise accounts; этот сохранённый ответ соответствует текущему экрану входа. В Console Privacy policy и Delete data URL указывают на `/app-privacy.html`; содержимое production-страницы намеренно не запрашивалось.

Найдены и исправлены локально два пробела: в Android добавлен общий PrivacyPolicyLink в Login и Profile, а `public/app-privacy.html` уточнён по профилю, Firebase/ML Kit, условному серверному OCR через OpenAI, private recovery и удалению данных. Ссылка использует тот же API environment через assetUrl, без передачи bearer token; отсутствие браузера даёт уведомление. Политика подготовлена локально, не опубликована. [Правила Google Play](https://support.google.com/googleplay/android-developer/answer/10144311) требуют доступности политики и внутри приложения. Файл политики на сервере должен соответствовать фактической конфигурации; локальный код сервиса OCR не доказывает, что он включён на production.

Новая попытка UI/recovery не завершена: собственный read-only AVD avia не закончил загрузку, в журнале SystemUI/PermissionController — DeadSystemException до установки приложения; на резервном read-only codex-r8 установка QA APK завершилась кодом ADB 255. Это не доказательство ошибки приложения и не успешная проверка восстановления. Не повторять бесконечный cold boot на перегруженном ПК и не заменять non-debuggable UI-проверку доступом run-as. Отдельно повторить на работоспособном стенде: несохранённый кадр WO и подтверждение Log Card после force-stop/удаления из недавних/reboot, несинхронизированный draft без сети, повтор Save без дубля, корректное восстановление No ASSY и двух unit_index/S/N, доступность Privacy policy до и после входа.

На основной локальной avia schema pending=0; через изолированный HTTPS API прошли вход, bootstrap, WO, template, processes, media и запись/чтение серверного draft. Это серверный round-trip, не восстановление Android-процесса. Свои QA-WO990104, пользователя, manual/unit/Parts/группы и draft удалили транзакционно, контрольные количества совпали с исходными. Новая БД и миграции не использовались. Оба собственных AVD и локальный PHP/TLS стенд остановлены, MySQL не останавливался. Доказательства и обновлённые результаты сборки — ignored `storage/app/codex/android-preupload-20261103/`; окончательный проверенный артефакт определяется `storage/app/codex/android-release-latest.json`, а не последней по времени папкой.

Открытые этапы: согласовать и сохранить исправленные Data safety ответы; отдельно опубликовать проверенную политику; закончить UI на release и телефон с локальным API (камера/EXIF, шильдики, OCR, уведомления). Схему/API production и доступ Google Review проверять только отдельным разрешённым этапом. Обновление установленной Play-версии 9→10 без очистки данных и pre-launch report проверяются после отдельной загрузки во внутренний трек; не давать тестерам/краулерам обращаться к production до согласования и готовности сервера. В этом аудите Console не сохранялась, AAB не загружался.

Рабочая сверка Data safety перед отдельным сохранением формы:

| Фактический путь | Категории для проверки | Назначение / что уточнить |
|---|---|---|
| Login и отправленные правки Profile | Email address, Name, Phone number, Other info для birthday/stamp; User IDs по фактическому использованию | Account management/App functionality; Name/Phone/Other info сейчас не выбраны. Не объявлять поле собранным только потому, что оно пришло с сервера; учитывать пользовательскую отправку через update |
| Камера и Save/Confirm | Photos | App functionality; загрузка и серверное хранение, отдельная условная обработка OCR провайдером |
| Firebase Messaging/Installations | Device or other IDs | App functionality для доставки; проверить auto-init, возможность отказа и lifecycle токенов |
| ML Kit OCR | Для версии 10 отдельные ML Kit Analytics/Diagnostics не добавлять только по зависимости | Уточнение последующим аудитом: SerialRecognizer не имеет callers и удалён R8; Read photo идёт через сервер. Более ранние активные версии Play проверять отдельно |
| Серверный NameplateRecognitionService | Photos/связанный контекст P/N при включённом распознавании | OpenAI используется условно; проверить включённость на целевом сервере и применимость service-provider исключения Shared |

Статическая проверка 16 КБ-выравнивания не является запуском на 16 КБ Android: отдельного установленного system image с 16k в имени локально не найдено. Такой runtime, как и физическое устройство, этим аудитом не покрыт.

После добавления Privacy policy пересобран финальный release 0.9.1(10): 45/45 JVM/R8-тестов (включая 14 RecoveryJournal), lint без Error/Fatal, подписи APK/AAB, zipalign/ELF 16K, BundleConfig PAGE_ALIGNMENT_16K и bundletool validate прошли. В оптимизированных APK/AAB есть Privacy policy и app-privacy.html; тестового CA/локального API нет, HTTP запрещён, debuggable=false. Новый кандидат — ignored `storage/app/codex/android-preupload-20261103/avia-0.9.1-10-release.aab`, SHA256 `5008a2548b6c541c4577b9fb8680720718ea99f89021747f6372e35588b904a6`. Он заменяет прежний android-http-release кандидат; прежние файлы и их протоколы сохранены. Сертификат нового AAB проверен заново и совпадает с ранее прочитанным в Console Upload key (64:6F:…:7C:20); наблюдение Console и новая проверка файла разделены в JSON. Итоговый отчёт — android-preupload-20261103/verification.json, latest pointer обновлён. Общая готовность к распространению остаётся false из-за перечисленных открытых этапов; никакой загрузки или публикации не было.

## Точные технические ответы Data safety для текущего AAB — 03/Nov/2026

Аудит относится к AAB SHA256 `5008a2548b6c541c4577b9fb8680720718ea99f89021747f6372e35588b904a6` и соответствующему локальному серверному коду. Артефакт и Kotlin-код не менялись. Полный машинный проект ответов, основания и границы — ignored `storage/app/codex/android-preupload-20261103/data-safety-target-20261103.json`. Это подготовка ответов, не применение формы.

Пользователь подтвердил: Google/Firebase и OpenAI обрабатывают данные по поручению Aviatechnik, рабочие сообщения адресованы внутренним сотрудникам; запросы удаления через администратора или lipikhin@yahoo.ca действительно обрабатываются. При этих условиях для перечисленных путей Shared=No по service-provider exception, включая ожидаемое открытие PDF во внешнем viewer по явному действию пользователя. Это не означает, что данные физически никогда не передаются подрядчикам. Условную серверную обработку OCR и FCM описать в политике; конфигурация production здесь не проверялась.

Step 2: collects/shares required data types — Yes; encrypted in transit — Yes; in-app account creation — My app does not allow users to create an account; external accounts — Yes / Through employment, or enterprise accounts; request deletion — Yes, оставить существующий `https://aviatechnik.ca/app-privacy.html`. Independent security review и UPI badges не отмечать. Действительность опубликованного URL не проверялась из-за запрета production-доступа.

Для всех следующих строк: Collected=Yes, Shared=No, processed ephemerally=No. F = App functionality, A = Account management. Обязательность относится к предоставлению данных для использования приложения, а не к required-валидации отдельного добровольного Profile Save.

| Data type в Console | Collection | Purposes | Основание |
|---|---|---|---|
| Personal info → Name | Optional | F, A | Добровольное редактирование профиля, имя отправителя внутренних сообщений |
| Personal info → Email address | Required | F, A | Обязательный вход в enterprise account |
| Personal info → User IDs | Required | F, A | Авторизованный аккаунт/сессия, авторы операций, recipient user_id |
| Personal info → Phone number | Optional | A | Необязательное поле профиля; телефонные контакты не читаются |
| Personal info → Other info | Optional | A | Birthday, work stamp, team в профиле |
| Messages → Other in-app messages | Optional | F | Paint message сохраняется в database notifications и условно зеркалируется через FCM; mail/SMS канала у NewMessageNotification нет |
| Photos and videos → Photos | Optional | F, A | WO/component/Paint/Log Card фото и avatar; Read photo передаёт кадр до Confirm |
| Files and docs → Files and docs | Optional | F | Снимок рабочего документа загружается и преобразуется в сохраняемый серверный PDF |
| App activity → Other user-generated content | Optional | F | Description, notes/comments, ввод P/N/S/N, черновики Log Card |
| App activity → Other actions | Optional | F | Сохраняемые start/finish/status операции WO и процессов с автором |
| Device or other IDs → Device or other IDs | Required | F | Firebase FID/FCM; auto-init не отключён; отказ POST_NOTIFICATIONS не останавливает создание идентификатора |

Нужно сохранить Email address и Photos и добавить остальные девять типов. Их существующие Step 4 отметки не экспортированы: IAB не вернул download-event для Export to CSV; выше приведены целевые значения, а не утверждение о прочитанных старых purposes/optional flags. При новой сверке Console сохранений не было.

Уточнение прежнего предположения о ML Kit: offline releaseRuntimeClasspath дал firebase-messaging24.0.2, firebase-installations18.0.0, text-recognition16.0.1/common18.11.0. SerialRecognizer и его coroutine-классы перечислены в R8 usage.txt как удалённые, callers в текущих исходниках нет; Read photo вызывает серверный recognize=true. В оставшемся MlKitInitProvider регистрируются lazy components; точные регистраторы Common/SharedPrefManager/Vision/Text проверены через javap, eager feature-компонентов нет. Поэтому по текущей статической цепочке не добавлять Analytics, Diagnostics, Other app performance data или App interactions исключительно из-за наличия ML Kit dependency. Это не результат runtime packet capture. Входящий в Firebase measurement-connector не равен полному Firebase Analytics SDK; Analytics/Crashlytics/Performance SDK в releaseRuntimeClasspath отсутствуют.

WO Search — локальный state.items.filter; Repository.list не передаёт введённый текст в Retrofit search. In-app search history не выбирать для версии 10. Также не выбирать Location, Contacts, Calendar, Installed apps, Web browsing history, финансовые/медицинские/рекламные данные, Emails/SMS, Video/Audio и Crash logs: в исследованном пути их сбор не найден. Device IDs относятся к Firebase, а не к рекламному ID. Только локальные private recovery/preview файлы отдельно не считаются off-device collection. Сохранённые серверные media/профиль/уведомления/документы и Firebase FID не являются ephemeral; store=false у OCR не отменяет эту оценку.

Перед сохранением есть отдельная граница: Google Play Data safety — общая форма по всем активным версиям/странам/трекам приложения, а не только по новому AAB. Полный реально распространённый Play/code9 в этом аудите не получен; если в нём исполняется ML Kit OCR или есть другие потоки, объединить их с этой таблицей и пересмотреть SDK purposes. Для текущего 10 технический проект готов; package-wide submit остаётся неподтверждённым до сверки активных старых сборок. Никакой новой миграции, изменения БД, пересборки, upload или production-запроса не выполнялось.

Источники: [Google Play: collection, sharing, optional, types и all active versions](https://support.google.com/googleplay/android-developer/answer/10787469?hl=en), [Firebase disclosure](https://firebase.google.com/docs/android/play-data-disclosure), [FID retention/auto-init](https://firebase.google.com/support/privacy), [ML Kit disclosure](https://developers.google.com/ml-kit/android-data-disclosure). Локальный текст app-privacy.html уточнён по текущему серверному OCR, внутренним сообщениям и условной ML Kit обработке других версий; публикации не было.

## Общий вариант Data safety для выпусков 9 и 10 — 03/Nov/2026

Console проверена только чтением: 9 (0.9.0) — Closed testing / Alpha, Available to testers on Google Play, Full rollout. В App bundle explorer показаны Active, имя original file 9.aab, размер24.7MB, targetSdk36/minSdk26, DEX4.65MB и mapping52.5MB. Также наблюдается 8 (0.8.0) в Internal testing с install base0.00%; 6 и7 — Inactive. Эти сведения не являются изменением треков.

Найден сохранённый артефакт выпуска9 в outputs прежнего release-workspace. AAB:24,692,353 байт, SHA256 `627e542a6815a0379102cb49a7a47cd019169a873c4ad68c0dea504f076cece9`; APK:45,531,252 байт, SHA256 `a10bdb9b000bdc631c2fbf904b1c3d6b4ba91d8e60b63a8c38132a53a9db9338`. APK metadata: com.aviatechnik.android / versionCode9 / versionName0.9.0. DEX APK и AAB побайтово совпал, embedded mapping имеет52,458,980 байт; подпись AAB проверена,453 подписанных payload entries, upload certificate64:6F:…:7C:20. Показанные Console характеристики согласуются с этим архивом. Текущие build outputs на E: отличаются по DEX и manifest и для анализа9 не подставлялись.

Идентичность Play-original подтверждена 03/Nov/2026: пользователь скачал Original file версии9 в `C:\Users\lipik\Downloads\9.aab`. Полный файл совпал с исследованным архивом по всем байтам, размеру24,692,353 и SHA256 `627e542a6815a0379102cb49a7a47cd019169a873c4ad68c0dea504f076cece9`. Копия сохранена в ignored run-каталоге как play-original-9.aab, исходный Downloads-файл не изменён. Прежнее ограничение идентификации9 закрыто; выводы embedded mapping/DEX теперь относятся к скачанному Original file. Доказательства — ignored `storage/app/codex/android-data-safety-9-10-20261103/`: artifact-inventory.json,9-embedded-mapping.txt,9-dex-evidence.json,data-flow-comparison.json и data-safety-final-9-and-10.json.

В9 embedded R8 mapping и disassembly подтверждают рабочий путь LogCardViewModel → SerialRecognizer.candidates → TextRecognition.getClient → TextRecognizer.process; это активный optional Log Card OCR. В10 тот же SerialRecognizer удалён R8, Read photo идёт через серверный API. API endpoint strings9 — подмножество10, в9 нет нового `/log-card/photo`; account/profile/photos/messages/work records покрываются прежними11 типами. Ancillary-проверка локального8: endpoint strings не добавили маршрутов к9, ML Kit/local OCR присутствует; это sanity check локального internal-архива, не доказательство SHA256 Play-original8.

По [документации ML Kit](https://developers.google.com/ml-kit/android-data-disclosure) выполняемый OCR SDK собирает per-installation identifiers, события использования, latency/error/configuration metrics для diagnostics/usage analytics. Отсюда техническая классификация: App interactions для событий использования OCR и Diagnostics для технических метрик; Other app performance data отдельно не дублировать для уже покрываемых Diagnostics значений. Отдельный Crashlytics или сбор всех app crash logs не установлен. Изображения обрабатываются ML Kit локально; цель Analytics относится к служебным данным SDK, а не к фото/P/N/S/N/email. Пакетная [форма Google Play](https://support.google.com/googleplay/android-developer/answer/10787469?hl=en) должна объединять практики активных версий; отсутствие этого пути в10 не позволяет убрать его из общей декларации, пока распространяется9.

**Окончательный локальный вариант для9+10 —13 типов.** Для каждой строки Collected=Yes, Shared=No на ранее подтверждённом processor/internal-only основании, processed ephemerally=No. F=App functionality; A=Account management; Analytics — отдельная цель SDK. Required/Optional — по самому строгому фактическому поведению версии, не по одному обязательному полю формы. Internal-only версия8 освобождена от включения в Data safety согласно Google Play; её дополнительная локальная проверка не является открытым условием завершения этой сверки.

| Data type | Collection | Purposes |
|---|---|---|
| Personal info → Name | Optional | F,A |
| Personal info → Email address | Required | F,A |
| Personal info → User IDs | Required | F,A |
| Personal info → Phone number | Optional | A |
| Personal info → Other info | Optional | A |
| Messages → Other in-app messages | Optional | F |
| Photos and videos → Photos | Optional | F,A |
| Files and docs → Files and docs | Optional | F |
| App activity → Other user-generated content | Optional | F |
| App activity → Other actions | Optional | F |
| Device or other IDs → Device or other IDs | Required | F,Analytics |
| App activity → App interactions | Optional | Analytics |
| App info and performance → Diagnostics | Optional | Analytics |

Изменения к проекту только для10: добавить последние две строки; в Device IDs добавить Analytics, сохранив Required и App functionality. Остальные11 строк не меняются. К ранее наблюдавшимся двум типам Console (Email/Photos) это означает добавление ещё11 типов, но не автоматическую отметку Analytics у всех данных. Не включать Advertising/marketing, Crash logs, отдельный Other app performance data, Location/Contacts или In-app search history только из-за присутствия SDK/permissions.

Step2 сохраняет прежний проект: collects data=Yes, encrypted in transit=Yes для документированных HTTPS API/SDK путей; account creation внутри приложения=No; внешние enterprise accounts=Yes; deletion request=Yes и существующийURL; badges не отмечать. В9 manifest разрешает HTTP, но разрешение само по себе не означает передачу по HTTP: production API URL обоих артефактов —HTTPS, media rebasing относится к тому же origin. Реальные production-переадресации/TLS в этом аудите не проверялись; encrypted=Yes не следует обосновывать якобы запрещённым HTTP в9. Существующий локальный draft политики описывает условный старый ML Kit и новый серверный OCR; live policy не читалась и не публиковалась.

Ни9, ни10 не запускались против production; packet capture пользовательских запросов не выполнялся. SHA256 текущего AAB10 повторно проверен и сохранён: `5008a2548b6c541c4577b9fb8680720718ea99f89021747f6372e35588b904a6`. На этапе подготовки сборки, БД, подпись и настройки Console не изменялись; новые ответы ещё не сохранялись. Дальнейшее сохранение отражено ниже. Доступность и содержание опубликованной политики, реальные production TLS-переадресации и остальные release/runtime gates этим аудитом не закрываются. При дальнейшем изменении набора активных версий повторно сверять общую форму, а не удалять Analytics сразу после одной загрузки10.

### Data safety сохранена, на review не отправлена — 03/Nov/2026

По отдельному разрешению пользователя завершены все13 карточек, на Preview повторно сверены типы, Required/Optional и цели, затем нажата итоговая Save. Console подтвердила «Change saved. Send for review in Publishing overview» и отдельным диалогом сообщила об успешном сохранении. В Publishing overview ровно одно изменение Data safety / Complete Data safety questionnaire находится в Changes not yet submitted for review. Save as draft и Submit 1 change for review не нажимались; AAB10 не загружался. Доказательства — ignored android-data-safety-9-10-20261103/console-final-save-verification.json и скриншоты подтверждения/Publishing overview.

На момент сохранения Google Play запустила quick checks; последующая проверка результата описана ниже. Managed publishing off прочитано, настройка не менялась: после будущей отправки и одобрения изменения могут опубликоваться автоматически. Перед отдельным review Data safety нужно подтвердить соответствие опубликованной политики/удаления сохранённым ответам; локальный файл не доказывает состояние live URL. Для релиза10 дополнительно открыты актуальный release UI/recovery, физический телефон/OCR/push, production schema/API и доступ Google Review; обновление9→10 и pre-launch report проверяются после отдельно разрешённой загрузки. Production-сервер и БД на этапе сохранения не подключались и не изменялись. overall_release_ready остаётся false; сохранение декларации не означает одобрение Google или готовность всего релиза.

### Политика сверена и завершена локально — 03/Nov/2026

Последующим read-only аудитом подтверждено завершение quick checks: Console показывает Your changes can now be sent for review; Data safety всё ещё в неотправленных изменениях. Анонимный GET опубликованной app-privacy.html вернул200: видимый текст от31/Jul/2026 совпал с прежней Git HEAD-редакцией. В ней не раскрыты новые поля/потоки и остаётся неверное для9 blanket no analytics. Отчёт — ignored android-data-safety-9-10-20261103/published-policy-review-20261103.json. Отправки на review и изменений production не было.

По запросу пользователя доработана только локальная public/app-privacy.html: таблица всех13 типов с целями и Required/Optional, user IDs/avatar, сообщения/PDF/рабочие действия, отдельные потоки ML Kit9 и серверного OCR10, обработчики Google/Firebase/OpenAI, private recovery10 и шаги запроса удаления. Уточнено, что сервисные данные также обрабатываются провайдерами; Shared=No по согласованному исключению не означает отсутствие такой обработки. Пользователь подтвердил отсутствие фиксированных сроков хранения/ответа: используются критерии необходимости, обязательного хранения maintenance/audit records и применимых требований, без выдуманного SLA или обещания немедленного удаления всего.

Статическая сверка13/13 строк с сохранённой Data safety и структура HTML пройдены; Required только Email/User IDs/Device IDs. Полный текст для чтения экспортирован из HTML в ignored app-privacy-final-20261103.txt, результат — local-policy-final-verification.json. Визуальная проверка не заявляется: локальный HTTP-preview недоступен, data URL заблокирован политикой браузера; обход не выполнялся, временный статический сервер остановлен. Новый текст не опубликован, Console в этой задаче не менялась, production не подключался. Перед review нужно отдельно опубликовать согласованный текст и проверить live URL; остальные release gates сохраняются.

### Server drafts and temporary Android files — 03/Nov/2026

Текущая модель 0.9.1(10) заменяет описанный выше durable recovery. Новые черновики создания Log Card сохраняются через существующий серверный API с подтверждением ответа и восстанавливаются только с сервера. Ошибка сети оставляет изменения в памяти текущего экрана и показывает Retry save; после завершения процесса неподтверждённые сервером изменения не восстанавливаются. Состояние камеры и редактора хранится в ViewModel, поэтому поворот и возврат из камеры в том же процессе сохраняют текущую операцию без записи черновика в SavedState/JSON.

Новые фото — cache/photos; PDF для просмотра — cache/docs. Очистка выполняется при успешном сохранении/отмене, завершении соответствующего ViewModel или сеанса и при следующем старте процесса. Постоянный дисковый кэш Coil отключён. Старые files/photos, files/docs и recovery-v1 читаются только для миграции: пользователь может просмотреть данные своего WO, отправить старый draft на сервер либо явно удалить локальные остатки. Фоновая загрузка неподтверждённых фото не выполняется; отложенный просмотр сохраняет старые файлы до явного выбора. Подтверждение удаления всех старых файлов отдельно предупреждает о данных других аккаунтов. Generation сеанса защищает новый вход от старых callbacks и очистки старого экрана. TokenStore / encrypted Remember me не изменён.

По указанию пользователя контакт локальной public/app-privacy.html для вопросов и удаления данных заменён на info@aviatechnik.ca. Политика описывает временные файлы и миграционное исключение; 13 типов/цели/обязательность Data safety сохранены. Production, Console и отправка на review в этой задаче не использовались. Изменения перенесены в основной avia-android-git после сверки исходных хешей, без commit/push.

Новый прогон и артефакты: ignored storage/app/codex/android-server-drafts-20261103. Окончательные результаты новой сборки приведены ниже; прежний AAB из android-preupload-20261103 не подтверждает новую реализацию.

Итог локального прогона новой модели — 03/Nov/2026: 47 release JVM/R8-тестов прошли, lint errors=0, подписи APK/AAB, bundletool validate и 16K alignment проверены. Новый AAB 0.9.1(10): storage/app/codex/android-server-drafts-20261103/avia-0.9.1-10-release.aab; SHA256 `1f1ebd5f7a44d50eb639118e7ae1161b955da028a9d8eb534320e719a6f71992`, 24,498,421 байт. Он заменяет прежний кандидат android-preupload. Upload certificate совпадает с ранее сохранённым Console fingerprint; свежего обращения к Console не было.

Отдельный minified/non-debuggable release с локальным HTTPS API прошёл на Android 15 (API35), read-only codex-r8: обе ориентации, фото WO, No ASSY, независимые S/N, фото Log Card с ручным подтверждением и создание/чтение карты. Серверный draft и Remember me восстановились после force-stop и реальной перезагрузки; неотправленный draft остался только в памяти до завершения процесса. Неподтверждённый JPEG не восстанавливался и не загружался автоматически; удаление временных JPEG и отсутствие новых recovery JSON проверены чтением только временных каталогов на собственном rooted AVD. Auth-файлы/токены не читались. Системный notification prompt наблюдался, выбран Allow, фактический grant подтверждён.

Во время прогона были System UI ANR и один клиентский upload timeout при серверном 200: системный Wait восстановил интерфейс; повтор Save того же кадра не создал дубль. Ошибки навигационного/scroll-помощника исправлены в ignored QA-скриптах, код приложения после финальной сборки не менялся. Это функциональная проверка с зафиксированными ограничениями стенда, без утверждения о плавности работы на реальном телефоне. Старые фото при простом просмотре сохраняются до успешного Save или явного Discard; миграционная логика проверена JVM-тестами, обновление через Play отдельно не проверялось.

QA-WO990105, синтетические пользователь/мануал/детали, две media-записи и Log Card удалены; исходные контрольные количества локальной avia восстановлены. Эмулятор и loopback HTTPS/PHP-службы остановлены. Новых миграций, отдельной копии/новой БД, production/Console обращений, commit/push и публикации не было. Политика локальная, контакт для вопросов и удаления — info@aviatechnik.ca; 13 типов Data safety сохранены. Подробный протокол — ignored verification.json. overall_release_ready=false: остаются публикация политики, совместимость production API, реальный телефон/камера/внешний OCR/push, Play update9→10 и pre-launch report. Отдельный сценарий удаления задачи из Recent apps в этом новом прогоне не выполнялся.

Порядок загрузки уточнён 03/Nov/2026 по актуальной [документации Google](https://support.google.com/googleplay/android-developer/answer/9842757?hl=en): pre-launch crawl может автоматически начаться уже при upload AAB, до публикации релиза, с учётом доступности лаборатории. Поэтому «только загрузить / сохранить draft» не гарантирует отсутствие запросов к серверу приложения. Текущий distribution AAB содержит production HTTPS API; при условии «production не трогаем» его не загружаем до отдельного согласования целевого сервера и автоматического тестирования. Предварительно закрываем локальный Recent apps сценарий, телефон с локальным QA-release и материалы релиза. Позже отдельно подтверждаем опубликованную политику, backend и доступ Google Review. После разрешённой загрузки/раздачи во внутреннем треке проверяем Play-signed обновление9→10 без удаления приложения/очистки данных и доступный pre-launch report. Тестовый QA-release с loopback API не предназначен для Play. Console в этой сверке не открывалась и не менялась.

### Recent apps — отдельный локальный прогон 03/Nov/2026

Сценарий закрыт на том же minified/non-debuggable QA-release0.9.1(10), SHA256 `c5f50fbff8fda3ba64350b11dae4d0667a32c3183f760db7e57223fac32ffabc`, с локальным HTTPS API; пересборки и изменений продуктового кода не было. Через UI изменён и подтверждён сервером draft синтетического WO990106. JPEG оставлен без Save, его наличие и нулевое число серверных media проверены. В настоящем Launcher Recent apps выбрана карточка Aviatechnik. Жест swipe не был принят; выполнено наблюдаемое действие карточки Close через UI Automation (не am force-stop и не Clear all). Task8 исчезла; Android сам завершил PID4180. Данные приложения во время сценария не очищались, reboot не выполнялся. При повторном открытии создана Task9/PID5476.

Пока задача отсутствовала, локальный серверный draft намеренно обновлён. Android показал новое значение RECENTS-SERVER-LATEST, выполнил свежий GET draft и не выполнял дополнительный POST login: восстановление с сервера и Remember me подтверждены. No ASSY и отдельные S/N остальных строк сохранены. Фото не восстановилось и не загрузилось автоматически; новых recovery JSON нет. Важное уточнение очистки: сразу после удаления задачи JPEG оставался в приватном cache/photos; он удалён при следующем Application.onCreate. Немедленное удаление файла при завершении процесса не подтверждено и не заявляется. Сам кадр имел предупреждение об ориентации; этот сценарий проверял очистку неподтверждённого файла, не качество съёмки/EXIF. Auth-файлы не читались.

Помощники уточнены под различие portrait/landscape и формат dumpsys: учитывать только заголовки Recent #, а не приписывать видимую системную сводку FallbackHome приложению. Для карточки использовано только объявленное Launcher-действие Close, проверенное по текущим accessibility actions. QA-WO, пользователь/мануал/компоненты, draft и токены удалены; исходные контрольные количества БД восстановлены, временные службы и read-only AVD остановлены. Новых миграций/копии БД, production/Console доступа, commit/push или публикации нет. Протокол: ignored storage/app/codex/android-recents-20261103/verification.json. Предыдущий незакрытый Recent apps пункт теперь выполнен; overall_release_ready=false сохраняется из-за оставшихся этапов телефона, политики, backend и Play.


### Contextual Android help — 03/Nov/2026

First phase completed locally for Log Card and photos. App UI stays English; help uses the existing User Guide languages EN/RU/UA/HE/DE/KZ/BE through a manual selector. Activity-scoped help state survives photo-layout rotation; selected-language Resources are passed into the native Dialog explicitly. See [Android section help](android-section-help.md) for scope, implementation, verified cases and the pending AAB rebuild. Other sections are not yet covered by full section help.


### Rebuilt release candidate — 04/Nov/2026

New signed 0.9.1(10) AAB includes all currently verified Android fixes and seven-language section help. Local artifact checks, 47 release tests, full lint, upload-signature comparison against saved Console evidence, bundle validation and 16 KB alignment passed. Earlier candidate paths above are historical. Current artifact, hashes and open release gates: [release report](android-release-0.9.1-10.md). Production and Console were not accessed; no upload or review submission occurred.
