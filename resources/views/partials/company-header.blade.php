{{--
    Intestazione dei documenti: riporta lo STUDIO che eroga il servizio, non
    il titolare del software. È lo studio il riferimento per il cliente e chi
    fattura la consulenza.

    Tutto il contenuto arriva da LetterheadService, che legge la
    configurazione dello studio CORRENTE: su una piattaforma con più studi,
    un documento generato per lo studio B porta l'intestazione dello studio B
    senza che chi lo genera ne sappia niente.

    Prima il sottotitolo era scritto qui dentro: i documenti di qualunque
    studio avrebbero portato le diciture di P.A.N., e nessuno se ne sarebbe
    accorto prima di vederne uno stampato.
--}}
@php
    $letterhead = app(\App\Services\Documents\LetterheadService::class)->toArray();
@endphp

<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;border-bottom:1px solid #DDD9CF;border-top:3px solid #2D5674;padding-top:10px;padding-bottom:10px;margin-bottom:12px;">
    <div>
        <p style="margin:0;font-size:15px;font-weight:700;">{{ $letterhead['name'] }}</p>

        @if($letterhead['subtitle'] !== '')
            <p style="margin:4px 0 0 0;font-size:11px;color:#1f2937;font-weight:600;">
                {{ $letterhead['subtitle'] }}
            </p>
        @endif

        @if($letterhead['address_line'] !== '')
            <p style="margin:4px 0 0 0;font-size:11px;color:#4b5563;">
                {{ $letterhead['address_line'] }}
            </p>
        @endif

        @if($letterhead['fiscal_line'] !== '')
            <p style="margin:2px 0 0 0;font-size:11px;color:#4b5563;">
                {{ $letterhead['fiscal_line'] }}
            </p>
        @endif

        @if($letterhead['contact_line'] !== '')
            <p style="margin:2px 0 0 0;font-size:11px;color:#4b5563;">
                {{ $letterhead['contact_line'] }}
            </p>
        @endif
    </div>

    @if($letterhead['logo'])
        <img src="{{ $letterhead['logo'] }}" alt="{{ $letterhead['name'] }}" style="height:50px;max-width:180px;object-fit:contain;">
    @endif
</div>

{{-- Attribuzione fissa della collana FIANCA (public/brand/BRAND.md): in piccolo, sotto l'intestazione dello studio. --}}
<p style="margin:-6px 0 12px 0;font-size:9px;letter-spacing:.08em;text-transform:uppercase;color:#55606E;">
    {{ config('fianca.product.name', 'FIANCA Growth') }} · prodotto da {{ config('fianca.software_owner.name', 'Growth Solution Technology') }} · in partnership con {{ config('fianca.partner.name') }}
</p>
