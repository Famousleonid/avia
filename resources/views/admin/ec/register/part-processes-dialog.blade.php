<link rel="stylesheet" href="{{ asset('css/part-processes-dialog.css') }}?v={{ hash_file('sha256', public_path('css/part-processes-dialog.css')) }}">
<script src="{{ asset('js/part-processes-dialog.js') }}?v={{ hash_file('sha256', public_path('js/part-processes-dialog.js')) }}" defer></script>
<dialog class="ec-route bg-body text-body" aria-labelledby="ec-route-title" data-part-route>
    <header>
        <div>
            <h2 id="ec-route-title">Part Processes</h2>
            <span data-route-caption></span>
        </div>
        <form method="dialog" data-no-spinner>
            <button class="btn btn-outline-secondary btn-sm" autofocus>Close</button>
        </form>
    </header>
    <div class="ec-route-body" tabindex="0"></div>
</dialog>
