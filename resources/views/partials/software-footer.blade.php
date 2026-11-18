{{--
    Piè di pagina dei documenti: attribuzione discreta del software.

    Separato dall'intestazione perché i due soggetti sono distinti: in testa
    lo studio che eroga il servizio, in fondo chi sviluppa la piattaforma.
    Se il titolare del software non è configurato, non viene stampato nulla.
--}}
@php
    $footer = app(\App\Services\Documents\LetterheadService::class)->footer();
@endphp

@if($footer['product'] !== '' || $footer['websites'] !== '')
    <div style="margin-top:14px;padding-top:8px;border-top:1px solid #e5e7eb;font-size:9px;color:#9ca3af;text-align:center;">
        @if($footer['product'] !== '')
            {{ $footer['product'] }}@if($footer['software_owner'] !== '') — software di {{ $footer['software_owner'] }}@endif
        @endif
        @if($footer['websites'] !== '')
            @if($footer['product'] !== '') &nbsp;·&nbsp; @endif
            {{ $footer['websites'] }}
        @endif
    </div>
@endif
