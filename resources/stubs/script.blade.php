{{-- Redline callback slot. Publish it with `php artisan vendor:publish --tag=redline-script`
     and return your own sections from the callback below. --}}
<script @if ($nonce) nonce="{{ $nonce }}" @endif>
    addEventListener('redline-ready', (event) => event.detail.onSystemData((element) => {
        // Runs at composer open with the selected page element, or null.
        // Return an object of named sections to merge into the report's `system` map.
        return {};
    }), { once: true });
</script>
