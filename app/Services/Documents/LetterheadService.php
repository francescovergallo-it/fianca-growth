<?php

namespace App\Services\Documents;

use App\Services\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;

/**
 * La carta intestata: un solo posto che sa com'è fatta.
 *
 * La usano l'export del piano investimenti, il report di profilazione e —
 * quando ci sarà — il mandato professionale. Tre documenti che vanno al
 * cliente con la stessa intestazione: scritta tre volte, diventa diversa tre
 * volte, e la differenza si nota solo quando il cliente li mette uno accanto
 * all'altro.
 *
 * Segue lo studio, non la piattaforma
 * -----------------------------------
 * Legge `config('owner_company.*')`, che da quando la configurazione è per
 * studio contiene i dati dello studio **corrente**. Un documento generato per
 * lo studio B porta l'intestazione dello studio B senza che il codice che lo
 * genera ne sappia niente.
 *
 * Il sottotitolo era scritto nel codice
 * -------------------------------------
 * «Direzione Aziendale | Marketing | Comunicazione…» stava dentro il partial
 * Blade. Su una piattaforma con più studi, i documenti di chiunque avrebbero
 * portato le diciture di P.A.N. — e nessuno se ne sarebbe accorto prima di
 * vederne uno stampato.
 */
class LetterheadService
{
    /** Dove si cercano i loghi caricati, per studio. */
    public const LOGO_DIRECTORY = 'branding';

    /** Estensioni accettate, in ordine di preferenza. */
    private const LOGO_EXTENSIONS = ['png', 'jpg', 'jpeg', 'svg'];

    /**
     * Tutto quello che serve a disegnare l'intestazione.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->text('display_name'),
            'subtitle' => $this->text('subtitle'),
            'admin_name' => $this->text('admin_name'),
            'address_line' => $this->addressLine(),
            'fiscal_line' => $this->fiscalLine(),
            'contact_line' => $this->contactLine(),
            'website' => $this->text('website_url'),
            'logo' => $this->logoDataUri(),
            'footer' => $this->footer(),
        ];
    }

    /**
     * «Via Roma 1, Taranto (TA)» — senza parentesi vuote né virgole appese.
     */
    public function addressLine(): string
    {
        $address = $this->text('address');
        $city = $this->text('city');
        $province = $this->text('province');

        $luogo = $city;

        if ($province !== '') {
            $luogo = $city === '' ? "({$province})" : "{$city} ({$province})";
        }

        return trim(implode(', ', array_filter([$address, $luogo])));
    }

    /**
     * «P.IVA 123 · REA TA-456 · SDI ABC1234».
     */
    public function fiscalLine(): string
    {
        $parti = [];

        if (($vat = $this->text('vat_number')) !== '') {
            $parti[] = "P.IVA {$vat}";
        }

        if (($rea = $this->text('rea_number')) !== '') {
            $parti[] = "REA {$rea}";
        }

        if (($sdi = $this->text('sdi_code')) !== '') {
            $parti[] = "SDI {$sdi}";
        }

        return implode(' · ', $parti);
    }

    public function contactLine(): string
    {
        $parti = [];

        if (($pec = $this->text('pec')) !== '') {
            $parti[] = "PEC {$pec}";
        }

        if (($email = $this->text('email')) !== '') {
            $parti[] = $email;
        }

        return implode(' · ', $parti);
    }

    /**
     * Il logo dello studio, già incorporato nel documento.
     *
     * Data URI e non un percorso: dompdf scarica le immagini remote solo se
     * glielo si permette, e un documento che dipende da una richiesta di rete
     * esce senza logo quando la rete è lenta — in silenzio.
     *
     * Ordine di ricerca: il file caricato per lo studio corrente, poi il logo
     * generale della piattaforma. Nessuno dei due: nessun logo, e
     * l'intestazione resta leggibile lo stesso.
     */
    public function logoDataUri(): ?string
    {
        foreach ($this->logoCandidates() as $path) {
            $uri = $this->encode($path);

            if ($uri !== null) {
                return $uri;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public function footer(): array
    {
        $siti = array_values(array_filter([
            $this->text('website_url'),
            $this->text('personal_website_url'),
        ]));

        return [
            'product' => trim((string) config('fianca.product.name', '')),
            'software_owner' => trim((string) config('fianca.software_owner.name', '')),
            'websites' => implode(' · ', array_map(
                fn (string $url): string => preg_replace('#^https?://(www\.)?|/$#', '', $url) ?? $url,
                $siti
            )),
        ];
    }

    /**
     * Il percorso su disco dove va messo il logo di uno studio.
     *
     * Convenzione invece di configurazione: `branding/<studio>.png`. Un campo
     * da compilare con un percorso sarebbe una cosa in più da sbagliare, e il
     * giorno in cui il file si sposta il campo resta a puntare nel vuoto.
     */
    public function logoPathFor(string $tenantId, string $extension = 'png'): string
    {
        return self::LOGO_DIRECTORY.'/'.$tenantId.'.'.$extension;
    }

    /** Uno solo per studio: con due formati vincerebbe il vecchio. */
    public function installLogo(string $tenantId, string $extension, string $content): void
    {
        $this->removeLogo($tenantId);

        Storage::disk('local')->put($this->logoPathFor($tenantId, $extension), $content);
    }

    public function removeLogo(string $tenantId): void
    {
        Storage::disk('local')->delete(array_map(fn (string $extension): string => $this->logoPathFor($tenantId, $extension), self::LOGO_EXTENSIONS));
    }

    public function hasOwnLogo(string $tenantId): bool
    {
        return array_filter(self::LOGO_EXTENSIONS, fn (string $extension): bool => Storage::disk('local')->exists($this->logoPathFor($tenantId, $extension))) !== [];
    }

    /**
     * @return array<int, string>
     */
    private function logoCandidates(): array
    {
        $tenant = (string) config('fianca.default_tenant', 'default');

        if (app()->bound(TenantContext::class)) {
            $tenant = app(TenantContext::class)->tenantId() ?? $tenant;
        }

        $percorsi = [];

        foreach (self::LOGO_EXTENSIONS as $ext) {
            $percorsi[] = Storage::disk('local')->path($this->logoPathFor($tenant, $ext));
        }

        // Il logo storico della piattaforma: resta come riserva finché uno
        // studio non carica il proprio.
        $percorsi[] = public_path('assets/branding/logo-pan.png');
        $percorsi[] = public_path('storage/pan4a/branding/logos/logo_pan_small.png');
        $percorsi[] = public_path('assets/branding/logo-pan4a-horizontal.svg');

        return $percorsi;
    }

    private function encode(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $binary = @file_get_contents($path);

        if (! is_string($binary) || $binary === '') {
            return null;
        }

        $mime = match (mb_strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'svg' => 'image/svg+xml',
            default => null,
        };

        if ($mime === null) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($binary);
    }

    private function text(string $key): string
    {
        return trim((string) config('owner_company.'.$key, ''));
    }
}
