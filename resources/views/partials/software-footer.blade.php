{{--
    Piè di pagina dei documenti: attribuzione discreta del software.

    Separato dall'intestazione perché i due soggetti sono distinti: in testa
    lo studio che eroga il servizio, in fondo chi sviluppa la piattaforma.
    Se il titolare del software non è configurato, non viene stampato nulla.
--}}
@php
    $productName = trim((string) config('fianca.product.name', ''));
    $softwareOwnerName = trim((string) config('fianca.software_owner.name', ''));
    $studioWebsite = trim((string) config('owner_company.website_url', ''));
    $personalWebsite = trim((string) config('owner_company.personal_website_url', ''));

    $websites = array_values(array_filter([$studioWebsite, $personalWebsite]));
@endphp

@if($productName !== '' || $websites !== [])
    <div style="margin-top:14px;padding-top:8px;border-top:1px solid #e5e7eb;font-size:9px;color:#9ca3af;text-align:center;">
        @if($productName !== '')
            {{ $productName }}@if($softwareOwnerName !== '') — software di {{ $softwareOwnerName }}@endif
        @endif
        @if($websites !== [])
            @if($productName !== '') &nbsp;·&nbsp; @endif
            {{ implode(' · ', array_map(fn (string $url): string => preg_replace('#^https?://(www\.)?|/$#', '', $url) ?? $url, $websites)) }}
        @endif
    </div>
@endif
