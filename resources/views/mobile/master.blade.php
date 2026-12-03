<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <link rel="icon" href="{{asset('img/favicon.webp')}}" type="image/png">
    <link rel="manifest" href="{{asset('manifest.json')}}">
    <meta name="keywords" content="avia, repair">
    <meta name="robots" content="none"> <!-- Выключение поисковых роботов  -->
    {{--<meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no"> --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'Aviatechnik') }}</title>
    @include('partials.user-scoped-storage')
    <link rel="stylesheet" href="{{asset('assets/Bootstrap 5/bootstrap.min.css')}}">
    <link href="{{asset('assets/Bootstrap 5/bootstrap-icons.css')}}" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('assets/vendor/flatpickr/4.6.13/flatpickr.min.css') }}">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@fancyapps/ui@5.0/dist/fancybox/fancybox.css"/>
    <link href="{{asset('assets/select2/css/select2.min.css')}}" rel="stylesheet"/>
    <link rel="stylesheet" href="{{asset('css/main.css')}}">
    <link rel="stylesheet" href="{{ asset('css/password-policy.css') }}?v={{ filemtime(public_path('css/password-policy.css')) }}">

    <script>
        (function () {
            const savedTheme = window.UserScopedStorage.getItem('theme') || 'dark';
            document.documentElement.setAttribute('data-bs-theme', @hasSection('theme-aware') savedTheme === 'light' ? 'light' : 'dark' @else 'dark' @endif);
        })();

        (function () {
            const gtId = window.UserScopedSessionStorage.getItem('restore_gt');
            if (!gtId) return;
            document.documentElement.dataset.restoreGt = gtId;
        })();


    </script>

    @yield('style')

    <style>
        html, body {
            width: 100%;
            height: 100%;
            margin: 0;
            padding: 0;
            overflow: hidden;
            background-color: #343A40;
        }

        .app-container {
            display: flex;
            flex-direction: column;
            height: 100vh;
        }

        .app-header {
            flex-shrink: 0; /* Запрет меню сжиматься */
        }

        .app-content {
            flex-grow: 1; /* Растягивается на все оставшееся место */
            overflow-y: auto; /* прокрутку ТОЛЬКО для контента, если он не помещается */
            min-height: 0; /* правильная работы flex-grow */
        }

        .mobile-landscape-warning {
            position: fixed;
            top: 50%;
            left: 50%;
            z-index: 20050;
            display: none;
            width: min(calc(100vw - 32px), 520px);
            transform: translate(-50%, -50%);
            padding: 20px 18px;
            border: 3px solid #fff;
            border-radius: 14px;
            background: #dc2626;
            box-shadow: 0 10px 35px rgba(0, 0, 0, .65);
            color: #fff;
            font-size: clamp(1.3rem, 6vw, 2rem);
            font-weight: 800;
            line-height: 1.2;
            text-align: center;
            text-transform: uppercase;
            pointer-events: none;
        }

        .mobile-landscape-warning.is-visible {
            display: block;
        }
    </style>

</head>
<body class="fade-page @yield('body-class')">
@include('components.status')
<div class="app-container @yield('app-container-class')">

    <div id="spinner-load" class=" spinner-border text-warning spinner-win" role="status">
        <span class="visually-hidden">Loading...</span>
    </div>

    <div class="app-header">
        @include('components.mobile-menu', ['position'   => 'top','workorder'  => $workorder ?? null,])
    </div>

    <main class="app-content">
        @yield('content')
    </main>

    <div class="app-footer-spacer" style="height: 10px;"></div>

</div>

<div id="mobileLandscapeWarning"
     class="mobile-landscape-warning"
     role="alert"
     aria-live="assertive"
     aria-hidden="true">
    TURN YOUR PHONE HORIZONTALLY!
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
@include('mobile.partials.photo-rejection')
<script src="{{asset('assets/Bootstrap 5/bootstrap.bundle.min.js')}}"></script>
<script src="https://cdn.jsdelivr.net/npm/@fancyapps/ui@5.0/dist/fancybox/fancybox.umd.js"></script>
<script src="{{asset('assets/select2/js/select2.min.js')}}"></script>
<script src="{{ asset('assets/vendor/flatpickr/4.6.13/flatpickr.min.js') }}"></script>
@include('components.session-heartbeat-config')
<script src="{{ asset('js/main.js') }}?v={{ filemtime(public_path('js/main.js')) }}"></script>
<script src="{{ asset('js/mobile-landscape-photo.js') }}?v={{ filemtime(public_path('js/mobile-landscape-photo.js')) }}"></script>
<script src="{{ asset('js/password-policy.js') }}?v={{ filemtime(public_path('js/password-policy.js')) }}"></script>
@include('components.temporary-password-reminder')
@include('components.screen-messages')

<script>
    document.addEventListener('DOMContentLoaded', () => {

        safeHideSpinner();

        const gtId = document.documentElement.dataset.restoreGt;
        const taskId = window.UserScopedSessionStorage.getItem('restore_task');
        if (!gtId) return;

        const collapse = document.getElementById(`gt-col-${gtId}`);
        if (collapse) {
            // отключаем анимацию на один раз
            collapse.classList.add('no-collapse-anim');

            // делаем "открыто" сразу (как будто уже открыто)
            collapse.classList.add('show');
            if (typeof initDatePickers === 'function') initDatePickers();
            collapse.setAttribute('aria-expanded', 'true');

            // кнопку тоже в правильное состояние
            const btn = document.querySelector(`[data-bs-target="#gt-col-${gtId}"]`);
            if (btn) btn.classList.remove('collapsed');

            // на всякий: убираем transition после кадра
            requestAnimationFrame(() => {
                collapse.classList.remove('no-collapse-anim');
                if (typeof initDatePickers === 'function') initDatePickers();
            });
        }

        // скроллим к нужной задаче после того как блок уже открыт
        if (taskId) {
            requestAnimationFrame(() => {
                const el = document.getElementById(`task-${taskId}`);
                if (typeof initDatePickers === 'function') initDatePickers();
                if (el) el.scrollIntoView({ block: 'center', behavior: 'auto' });
                window.UserScopedSessionStorage.removeItem('restore_gt');
                window.UserScopedSessionStorage.removeItem('restore_task');
            });
        }
    });
</script>

<script>
    document.addEventListener('DOMContentLoaded', () => {
        const gtId   = window.UserScopedSessionStorage.getItem('restore_gt');
        const taskId = window.UserScopedSessionStorage.getItem('restore_task');

        if (!gtId || !taskId) return;

        // раскрываем нужный GT
        const collapseEl = document.getElementById(`gt-col-${gtId}`);
        if (collapseEl) {
            const bs = bootstrap.Collapse.getOrCreateInstance(collapseEl, { toggle: false });
            bs.show();
        }

        // после раскрытия — скроллим к task (без дёргания)
        setTimeout(() => {
            const el = document.getElementById(`task-${taskId}`);
            if (el) el.scrollIntoView({ block: 'center', behavior: 'auto' });

            window.UserScopedSessionStorage.removeItem('restore_gt');
            window.UserScopedSessionStorage.removeItem('restore_task');
            window.UserScopedSessionStorage.removeItem('restore_scroll');
        }, 150);
    });

    function formatWo(number) {
        return number.toString().replace(/\B(?=(\d{3})+(?!\d))/g, " ");
    }

    const projectDateMonths = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

    function parseProjectDate(value) {
        const match = String(value || '').trim().match(/^(\d{1,2})[/.]([a-z]{3})[/.](\d{4})$/i);
        if (!match) return null;

        const day = Number(match[1]);
        const month = projectDateMonths.indexOf(match[2].toLowerCase());
        const year = Number(match[3]);
        if (!day || month < 0 || !year) return null;

        const date = new Date(year, month, day);
        return date.getFullYear() === year && date.getMonth() === month && date.getDate() === day ? date : null;
    }

    function formatProjectDate(date) {
        if (!(date instanceof Date) || Number.isNaN(date.getTime())) return '';
        const month = projectDateMonths[date.getMonth()];
        const displayMonth = month.charAt(0).toUpperCase() + month.slice(1);
        return String(date.getDate()).padStart(2, '0') + '/' + displayMonth + '/' + date.getFullYear();
    }

    function initProjectDatePickers(root = document) {
        if (typeof flatpickr === 'undefined') return;

        root.querySelectorAll('input[data-project-date]').forEach(input => {
            if (input._projectDatePicker) return;

            input._projectDatePicker = flatpickr(input, {
                allowInput: true,
                dateFormat: 'd/M/Y',
                defaultDate: parseProjectDate(input.value) || null,
                disableMobile: true,
                formatDate: formatProjectDate,
                parseDate: parseProjectDate,
                onChange(selectedDates) {
                    input.value = selectedDates[0] ? formatProjectDate(selectedDates[0]) : '';
                },
                onClose() {
                    const parsed = parseProjectDate(input.value);
                    if (parsed) {
                        input.value = formatProjectDate(parsed);
                    }
                },
            });
        });
    }

    function initAfterLoad() {
        hideLoadingSpinner();
        initProjectDatePickers();


        // сюда добавить общий код для всех моб.страниц общие слушатели и т.д

    }

    function initDatePickers() {
        if (typeof flatpickr === 'undefined') return;

        document.querySelectorAll('input[data-fp]').forEach(src => {
            if (src._flatpickr) return;

            flatpickr(src, {
                altInput: true,
                altFormat: "d/M/Y",
                dateFormat: "Y-m-d",
                allowInput: false,
                disableMobile: true,

                onReady(selectedDates, dateStr, instance) {
                    if (instance.altInput) instance.altInput.value = instance.altInput.value.toLowerCase();
                },


                onChange(selectedDates, dateStr, instance) {
                    if (instance.altInput) instance.altInput.value = instance.altInput.value.toLowerCase();

                    const alt  = instance.altInput;
                    const wrap = alt ? alt.closest('.date-field') : null;

                    if (wrap) {
                        // src.value = "Y-m-d" или пусто
                        if (src.value) wrap.classList.add('has-finish');
                        else wrap.classList.remove('has-finish');
                    }

                    const form = src.closest('form');
                    if (!form) return;
                    // 1) сохранить какой GT открыт + какой task + scroll
                    const gtId   = src.dataset.gt;
                    const taskId = src.dataset.task;

                    if (gtId && taskId) {
                        window.UserScopedSessionStorage.setItem('restore_gt', gtId);
                        window.UserScopedSessionStorage.setItem('restore_task', taskId);
                    }
                    window.UserScopedSessionStorage.setItem('restore_scroll', String(window.scrollY));
                    safeShowSpinner();
                    if (form.requestSubmit) form.requestSubmit();
                    else form.submit();
                },

                onReady(selectedDates, dateStr, instance) {
                    instance.altInput.classList.add('form-control','form-control-sm','w-100','fp-alt');
                    src.style.display = 'none';

                    const wrap = instance.altInput.closest('.date-field');
                    if (wrap) wrap.classList.toggle('has-finish', !!src.value);
                },
                onOpen: (_, __, fp) => {
                    fp._input.blur(); // 💥 убирает клавиатуру iOS
                },

            });
        });

        document.body.classList.add('fp-ready');
    }


    window.addEventListener('load', initAfterLoad);
</script>

@yield('scripts')

@include('components.app-confirm')

</body>
</html>

