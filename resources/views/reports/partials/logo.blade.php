{{--
    Institutional mark: the Mr Lana logo (public/images/brand/mr-lana-logo.png)
    embedded as a data: URI, because reports load nothing from the network
    (their CSP only allows data: images). A $logo passed in (also a data: URI)
    takes precedence; if the file is missing, the default MessagesSquare mark.
--}}
@php
    if (blank($logo ?? null)) {
        $brandLogoPath = public_path('images/brand/mr-lana-logo.png');
        $logo = is_file($brandLogoPath)
            ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($brandLogoPath))
            : null;
    }
@endphp
@if (filled($logo))
    <img class="brand-logo" src="{{ $logo }}" alt="Mr Lana">
@else
    <span class="brand-mark" aria-hidden="true">
        <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="#ffffff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M16 10a2 2 0 0 1-2 2H6.828a2 2 0 0 0-1.414.586l-2.202 2.202A.71.71 0 0 1 2 14.286V4a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/>
            <path d="M20 9a2 2 0 0 1 2 2v10.286a.71.71 0 0 1-1.212.502l-2.202-2.202A2 2 0 0 0 17.172 19H10a2 2 0 0 1-2-2v-1"/>
        </svg>
    </span>
@endif
