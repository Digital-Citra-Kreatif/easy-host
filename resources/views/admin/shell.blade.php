{{-- Keep Sunrice's shell and CSP intact; add only the app's preview link behavior. --}}
@php
    $shell = view('sunrice-admin::app', ['page' => $page])->render();
    $end = strrpos($shell, '</body>');
@endphp
@if ($end === false)
    {!! $shell !!}
@else
    {!! substr($shell, 0, $end) !!}
    <script defer src="{{ asset('easy-host/preview-tabs.js').'?v='.request()->attributes->get('easyhost.preview-tabs-version') }}"
        data-domain-template="{{ (new \App\Models\Site(['subdomain' => 'preview']))->url() }}"
        data-easyhost-preview-route="{{ route('sunrice.admin.sites.preview', ['site' => '__site__'], absolute: false) }}"
        @if (Vite::cspNonce()) nonce="{{ Vite::cspNonce() }}" @endif></script>
    {!! substr($shell, $end) !!}
@endif
