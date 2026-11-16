{{--
    Intestazione dei documenti: riporta lo STUDIO che eroga il servizio
    (config/owner_company.php), non il titolare del software. È lo studio il
    riferimento per il cliente e chi fattura la consulenza.
--}}
@php
    $companyName = config('owner_company.display_name', '');
    $companyAddress = trim((string) config('owner_company.address', ''));
    $companyCity = trim((string) config('owner_company.city', ''));
    $companyProvince = trim((string) config('owner_company.province', ''));
    $companyVat = trim((string) config('owner_company.vat_number', ''));
    $companyRea = trim((string) config('owner_company.rea_number', ''));
    $companyPec = trim((string) config('owner_company.pec', ''));
    $companyEmail = trim((string) config('owner_company.email', ''));
    $companySdi = trim((string) config('owner_company.sdi_code', ''));

    $logoDataUri = null;
    $logoPath = public_path('storage/pan4a/branding/logos/logo_pan_small.png');
    if (is_string($logoPath) && $logoPath !== '' && file_exists($logoPath)) {
        $logoBinary = @file_get_contents($logoPath);
        if (is_string($logoBinary) && $logoBinary !== '') {
            $logoDataUri = 'data:image/png;base64,'.base64_encode($logoBinary);
        }
    }
@endphp

<div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;border-bottom:1px solid #d1d5db;padding-bottom:10px;margin-bottom:12px;">
    <div>
        <p style="margin:0;font-size:15px;font-weight:700;">{{ $companyName }}</p>
        <p style="margin:4px 0 0 0;font-size:11px;color:#1f2937;font-weight:600;">
            Direzione Aziendale | Marketing | Comunicazione | Sviluppo Etico e Umano
        </p>
        @if($companyAddress !== '' || $companyCity !== '' || $companyProvince !== '')
            <p style="margin:4px 0 0 0;font-size:11px;color:#4b5563;">
                {{ trim($companyAddress.' '.$companyCity.' ('.$companyProvince.')') }}
            </p>
        @endif
        <p style="margin:2px 0 0 0;font-size:11px;color:#4b5563;">
            @if($companyVat !== '') P.IVA {{ $companyVat }} @endif
            @if($companyRea !== '') | REA {{ $companyRea }} @endif
            @if($companySdi !== '') | SDI {{ $companySdi }} @endif
        </p>
        @if($companyPec !== '' || $companyEmail !== '')
            <p style="margin:2px 0 0 0;font-size:11px;color:#4b5563;">
                @if($companyPec !== '') PEC {{ $companyPec }} @endif
                @if($companyEmail !== '') | Email {{ $companyEmail }} @endif
            </p>
        @endif
    </div>
    @if($logoDataUri)
        <img src="{{ $logoDataUri }}" alt="{{ $companyName }}" style="height:50px;max-width:180px;object-fit:contain;">
    @endif
</div>

