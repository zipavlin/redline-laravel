<!-- Redline -->
{{-- The widget is a Vue Custom Element (Shadow DOM). Only its transport URLs are
     baked into the HTML; capability flags (features, guest reporting, auth
     fields/registration, CSRF names) are fetched from GET /redline/api/bootstrap
     at mount. The stylesheet is compiled into the script and injected into the
     shadow root, so no separate CSS link is needed. --}}
@php($nonce = \Illuminate\Support\Facades\Vite::cspNonce())
<redline-widget
    id="redline-widget"
    api="{{ $url }}"
    dashboard="{{ $dashboard }}"
    theme="{{ request()->cookie('redline_theme', 'dark') }}"
    csrf="{{ $csrfCookie }}"
></redline-widget>
@includeIf('redline::script', ['nonce' => $nonce])
@if ($vite)
    <script type="module" src="{{ $vite }}/@@vite/client" @if ($nonce) nonce="{{ $nonce }}" @endif></script>
    <script type="module" src="{{ $vite }}/src/widget.ts" @if ($nonce) nonce="{{ $nonce }}" @endif></script>
@else
    {{-- data-redline-capture is injection configuration (like ?v=): the widget
         script reads its own tag to install diagnostics capture eagerly. Dev
         ESM tags never carry it - there capture waits for bootstrap. --}}
    <script src="{{ url('vendor/redline/redline.js') }}?v={{ $version }}" @if ($capture ?? false) data-redline-capture @endif @if ($nonce) nonce="{{ $nonce }}" @endif></script>
@endif
<!-- end Redline -->
