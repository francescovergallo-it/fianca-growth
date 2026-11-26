<?php

namespace App\Services\Documents;

use Illuminate\Support\Carbon;

/**
 * Riconoscere se un documento è firmato digitalmente, e da chi.
 *
 * Perché serve, e che cosa fa
 * ---------------------------
 * Alcuni documenti della rendicontazione arrivano firmati digitalmente: una
 * perizia asseverata, una dichiarazione, una liberatoria in **CAdES** (`.p7m`)
 * o **PAdES** (il PDF firmato). Chi li riceve deve sapere due cose: che il file
 * *è* firmato, e **chi** l'ha firmato.
 *
 * Quello che NON fa, e va detto chiaramente
 * -----------------------------------------
 * **Non verifica la validità della firma.** Una verifica vera richiede la
 * catena dei certificati, le liste di revoca, il controllo temporale: senza,
 * l'unica cosa che si può dire è «c'è una firma, intestata a questo nome».
 *
 * La differenza conta: «firma valida» è un'affermazione legale, e produrla da
 * un'ispezione del file significherebbe dichiarare valido anche un certificato
 * revocato o scaduto. Qui si risponde «firmato da X», e la validità resta una
 * cosa che si verifica con gli strumenti che la verificano.
 *
 * Perché serve `openssl`, e cosa succede senza
 * --------------------------------------------
 * Lo sbustamento CAdES usa `openssl`. Quando non c'è, la risposta è **«non si
 * può dire»** e non «non firmato»: dire che un documento firmato non lo è
 * farebbe rifiutare un documento valido.
 */
class SignatureInspector
{
    /**
     * Ispeziona un file.
     *
     * @return array<string, mixed>
     */
    public function inspect(string $percorso): array
    {
        if (! is_file($percorso) || ! is_readable($percorso)) {
            return $this->sconosciuto('Il file non è leggibile.');
        }

        $contenuto = file_get_contents($percorso);

        if ($contenuto === false || $contenuto === '') {
            return $this->sconosciuto('Il file è vuoto.');
        }

        $estensione = mb_strtolower(pathinfo($percorso, PATHINFO_EXTENSION));

        if ($estensione === 'p7m' || $this->looksLikeCades($contenuto)) {
            return $this->ispezionaCades($percorso, $contenuto);
        }

        if (str_starts_with($contenuto, '%PDF-')) {
            return $this->ispezionaPades($contenuto);
        }

        return [
            'signed' => false,
            'format' => null,
            'signers' => [],
            'checked' => true,
            'message' => 'Il documento non risulta firmato digitalmente.',

            /*
             * «Non firmato» non è un difetto.
             *
             * La maggior parte dei documenti non deve essere firmata: dirlo
             * come un problema produrrebbe un avviso su ogni fattura.
             */
            'is_problem' => false,
        ];
    }

    /**
     * Una busta CAdES: `.p7m` o contenuto PKCS#7.
     */
    private function looksLikeCades(string $contenuto): bool
    {
        // L'intestazione DER di una busta PKCS#7, o la forma PEM.
        return str_contains(substr($contenuto, 0, 64), '-----BEGIN PKCS7')
            || str_starts_with($contenuto, "\x30\x82");
    }

    /**
     * @return array<string, mixed>
     */
    private function ispezionaCades(string $percorso, string $contenuto): array
    {
        if (! function_exists('openssl_pkcs7_verify')) {
            /*
             * Senza openssl non si dice «non firmato».
             *
             * Dire che un documento firmato non lo è farebbe rifiutare un
             * documento valido: il risultato è «non si può dire», che manda
             * a guardarlo a mano.
             */
            return $this->sconosciuto(
                'Il documento sembra firmato in CAdES (.p7m), ma su questo server manca '
                .'l\'estensione OpenSSL: non si può leggere chi l\'ha firmato.'
            );
        }

        $certificati = tempnam(sys_get_temp_dir(), 'firma-');

        if ($certificati === false) {
            return $this->sconosciuto('Non si è potuto creare un file temporaneo per l\'ispezione.');
        }

        /*
         * `PKCS7_NOVERIFY`: si legge, non si valida.
         *
         * Serve a estrarre i certificati dei firmatari senza pretendere una
         * catena di fiducia che su questo server non c'è. La validità della
         * firma resta una cosa che si verifica altrove, e il risultato lo
         * dichiara.
         */
        $esito = @openssl_pkcs7_verify(
            $percorso,
            PKCS7_NOVERIFY,
            $certificati
        );

        $firmatari = $this->leggiFirmatari($certificati);

        @unlink($certificati);

        if ($firmatari === [] && $esito !== true) {
            return $this->sconosciuto(
                'Il file sembra una busta firmata ma non si è riusciti a leggerla: '
                .'potrebbe essere malformata o cifrata.'
            );
        }

        return [
            'signed' => true,
            'format' => 'CAdES',
            'signers' => $firmatari,
            'checked' => true,
            'message' => $firmatari === []
                ? 'Documento firmato in CAdES, ma il nome del firmatario non è leggibile.'
                : sprintf(
                    'Documento firmato in CAdES da: %s. ATTENZIONE: la VALIDITÀ della firma '
                    .'non è stata verificata — serve il controllo dei certificati e delle '
                    .'revoche.',
                    implode(', ', array_column($firmatari, 'name'))
                ),
            'is_problem' => false,
        ];
    }

    /**
     * I nomi dei firmatari dai certificati estratti.
     *
     * @return array<int, array<string, mixed>>
     */
    private function leggiFirmatari(string $percorsoCertificati): array
    {
        if (! is_file($percorsoCertificati)) {
            return [];
        }

        $pem = file_get_contents($percorsoCertificati);

        if ($pem === false || $pem === '') {
            return [];
        }

        preg_match_all(
            '/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s',
            $pem,
            $trovati
        );

        $firmatari = [];

        foreach ($trovati[0] as $certificato) {
            $dati = @openssl_x509_parse($certificato);

            if ($dati === false) {
                continue;
            }

            $soggetto = $dati['subject'] ?? [];

            $firmatari[] = [
                'name' => (string) ($soggetto['CN'] ?? $soggetto['O'] ?? 'nome non leggibile'),
                'organization' => $soggetto['O'] ?? null,
                'issuer' => $dati['issuer']['CN'] ?? ($dati['issuer']['O'] ?? null),

                /*
                 * Le date del CERTIFICATO, non della firma.
                 *
                 * Un certificato valido oggi non dice che lo fosse al momento
                 * della firma, e viceversa: la distinzione si scrive, perché
                 * chiamarla «data della firma» sarebbe un'affermazione falsa
                 * su un documento che potrebbe essere di tre anni fa.
                 */
                'certificate_valid_from' => isset($dati['validFrom_time_t'])
                    ? Carbon::createFromTimestamp((int) $dati['validFrom_time_t'])->toDateString()
                    : null,
                'certificate_valid_to' => isset($dati['validTo_time_t'])
                    ? Carbon::createFromTimestamp((int) $dati['validTo_time_t'])->toDateString()
                    : null,
            ];
        }

        return $firmatari;
    }

    /**
     * Un PDF firmato in PAdES.
     *
     * Il riconoscimento è strutturale: un PDF con firma dichiara un campo di
     * tipo `/Sig` e un `/ByteRange`. Non si leggono i firmatari — per quelli
     * servirebbe interpretare il contenuto della firma — e il risultato lo
     * dice invece di tacere.
     *
     * @return array<string, mixed>
     */
    private function ispezionaPades(string $contenuto): array
    {
        $haFirma = str_contains($contenuto, '/ByteRange')
            && (str_contains($contenuto, '/Sig') || str_contains($contenuto, '/Adbe.pkcs7'));

        if (! $haFirma) {
            return [
                'signed' => false,
                'format' => null,
                'signers' => [],
                'checked' => true,
                'message' => 'Il PDF non risulta firmato digitalmente.',
                'is_problem' => false,
            ];
        }

        return [
            'signed' => true,
            'format' => 'PAdES',
            'signers' => [],
            'checked' => true,
            'message' => 'PDF firmato digitalmente (PAdES). Il nome del firmatario e la '
                .'VALIDITÀ della firma non sono stati verificati: servono il controllo dei '
                .'certificati e delle revoche.',
            'is_problem' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sconosciuto(string $messaggio): array
    {
        return [
            /*
             * `null` e non `false`: non si sa.
             *
             * Chi chiama deve poter distinguere «non firmato» da «non si è
             * potuto guardare», perché nel secondo caso qualcuno deve aprirlo.
             */
            'signed' => null,
            'format' => null,
            'signers' => [],
            'checked' => false,
            'message' => $messaggio,
            'is_problem' => false,
        ];
    }
}
