{{-- Visitor tracking & cookie consent (module visitor-tracking). Runs before analytics / pixels. --}}
<script>
window.__SK_TRACKING__ = @json($config);
{!! $core !!}
</script>
<script src="{{ $trackerUrl }}" defer></script>
