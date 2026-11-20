<?php

namespace Tests\Feature\Documents;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Il foglio di validazione normativa da consegnare al consulente.
 *
 * Questo test esiste perché il parser ha già perso due cose in silenzio,
 * durante la scrittura:
 *
 * 1. la tabella da compilare da zero («per ogni bando, quale settore de
 *    minimis») — le sue righe erano vuote, e venivano scartate insieme alla
 *    riga di separazione del Markdown;
 * 2. la domanda della sezione sugli scaglioni, che sta in prosa e non in un
 *    elenco numerato: nel foglio arrivava l'esempio del calcolo senza la
 *    domanda.
 *
 * In entrambi i casi il foglio sembrava completo. **Un foglio che omette una
 * domanda è peggio di nessun foglio**: il consulente conferma quello che vede,
 * e il valore dimenticato resta non validato sembrando validato.
 *
 * Si verifica **aprendo il file prodotto**, non controllando che il comando
 * finisca senza errori.
 */
class ValidationSheetTest extends TestCase
{
    use RefreshDatabase;

    private string $source;

    private string $out;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = storage_path('app/tmp/scheda-prova-'.uniqid().'.md');
        $this->out = storage_path('app/tmp/scheda-prova-'.uniqid().'.xlsx');

        if (! is_dir(dirname($this->source))) {
            mkdir(dirname($this->source), 0777, true);
        }

        file_put_contents($this->source, $this->markdown());
    }

    protected function tearDown(): void
    {
        foreach ([$this->source, $this->out] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    private function genera(): array
    {
        Artisan::call('fianca:validation-sheet', [
            '--source' => $this->source,
            '--out' => $this->out,
        ]);

        $this->assertFileExists($this->out);

        $book = IOFactory::load($this->out);

        $fogli = [];

        foreach ($book->getAllSheets() as $sheet) {
            $fogli[$sheet->getTitle()] = $sheet->toArray();
        }

        return $fogli;
    }

    /**
     * Tutte le celle del foglio, come un unico testo: serve per le verifiche
     * «questa cosa c'è da qualche parte».
     */
    private function testo(array $righe): string
    {
        $pezzi = [];

        foreach ($righe as $riga) {
            foreach ($riga as $cella) {
                if ($cella !== null && $cella !== '') {
                    $pezzi[] = (string) $cella;
                }
            }
        }

        return implode("\n", $pezzi);
    }

    // ------------------------------------------------------------------

    public function test_ogni_numero_ha_una_riga_sua(): void
    {
        $fogli = $this->genera();

        $valori = $fogli['Valori da confermare'];

        /*
         * Tre numeri sulla stessa voce diventano tre righe, non una riga con
         * due numeri nelle note: una colonna «Confermo» per riga, altrimenti
         * due numeri su tre non hanno una casella in cui essere confermati.
         */
        $micro = array_values(array_filter(
            $valori,
            fn (array $riga): bool => ($riga[2] ?? '') === 'Micro'
        ));

        $this->assertCount(3, $micro);

        $cosa = array_map(fn (array $riga): string => (string) ($riga[3] ?? ''), $micro);

        $this->assertContains('ULA massimi', $cosa);
        $this->assertContains('Fatturato massimo', $cosa);
        $this->assertContains('Attivo di bilancio massimo', $cosa);
    }

    public function test_con_un_solo_valore_la_colonna_cosa_resta_vuota(): void
    {
        $fogli = $this->genera();

        $riga = array_values(array_filter(
            $fogli['Valori da confermare'],
            fn (array $r): bool => ($r[2] ?? '') === 'Generale'
        ));

        $this->assertCount(1, $riga);

        // «Valore nel sistema» ripetuto su ogni riga occuperebbe una colonna
        // per non dire niente. (Una cella vuota torna `null` dal file, non
        // stringa vuota: si verifica che sia vuota, non che sia '').
        $this->assertEmpty($riga[0][3] ?? null);
        $this->assertSame('300.000 €', (string) ($riga[0][4] ?? ''));
    }

    public function test_la_tabella_da_compilare_non_si_perde(): void
    {
        $fogli = $this->genera();

        $this->assertArrayHasKey('Da compilare', $fogli);

        $testo = $this->testo($fogli['Da compilare']);

        /*
         * Le righe di questa tabella sono vuote di proposito: sono quelle che
         * il consulente deve riempire. Scartarle perché vuote faceva sparire
         * l'intera richiesta, e lui non sapeva nemmeno che esistesse.
         */
        $this->assertStringContainsString('Bando che seguiamo', $testo);
        $this->assertStringContainsString('Settore de minimis', $testo);

        // E i valori ammessi, altrimenti la colonna si riempie a fantasia.
        $this->assertStringContainsString('generale', $testo);
    }

    public function test_una_domanda_in_prosa_arriva_nel_foglio(): void
    {
        $fogli = $this->genera();

        $testo = $this->testo($fogli['Domande aperte']);

        // La domanda vera della sezione, che non sta in un elenco numerato.
        $this->assertStringContainsString('quale delle due dicono i nostri mandati', $testo);
    }

    public function test_una_domanda_spezzata_a_capo_si_ricuce(): void
    {
        $fogli = $this->genera();

        $testo = $this->testo($fogli['Domande aperte']);

        /*
         * Il documento va a capo, quindi la domanda comincia su una riga e il
         * punto interrogativo sta su quella dopo. Prendendo solo l'ultima riga
         * al consulente arrivava un frammento incomprensibile.
         */
        $this->assertStringContainsString('La soglia di avviso', $testo);
        $this->assertStringContainsString('ti va bene 80%', $testo);
    }

    public function test_le_domande_numerate_arrivano_intere(): void
    {
        $fogli = $this->genera();

        $testo = $this->testo($fogli['Domande aperte']);

        // La continuazione indentata fa parte della domanda.
        $this->assertStringContainsString('impresa unica', $testo);
        $this->assertStringContainsString('serve un collegamento fra le anagrafiche', $testo);
    }

    public function test_le_sezioni_di_servizio_non_vanno_al_consulente(): void
    {
        $fogli = $this->genera();

        $tutto = $this->testo($fogli['Valori da confermare'])
            ."\n".$this->testo($fogli['Domande aperte']);

        // «Dove stanno i valori (per chi sviluppa)» non riguarda lui, e lo
        // manderebbe a leggere di codice.
        $this->assertStringNotContainsString('StateAidLedger', $tutto);
    }

    public function test_un_documento_illeggibile_e_un_errore_non_un_foglio_vuoto(): void
    {
        file_put_contents($this->source, "Nessuna sezione qui dentro.\n");

        $esito = Artisan::call('fianca:validation-sheet', [
            '--source' => $this->source,
            '--out' => $this->out,
        ]);

        /*
         * Un foglio vuoto prodotto senza lamentarsi verrebbe mandato così:
         * meglio un comando che fallisce e lo dice.
         */
        $this->assertSame(1, $esito);
        $this->assertFileDoesNotExist($this->out);
    }

    /**
     * Un documento di prova con la stessa forma di quello vero.
     */
    private function markdown(): string
    {
        return <<<'TESTO'
# Scheda di prova

Testo introduttivo che non va nel foglio.

---

## 1. Plafond de minimis — priorità **alta**

| Settore | Valore nel sistema | Confermi? | Fonte |
|---|---|---|---|
| Generale | **300.000 €** | | |
| Agricoltura | **50.000 €** | | |

**Domande aperte**

1. il periodo di 36 mesi si conta sull'**impresa unica** o sulla singola
   partita IVA? Oggi il registro è per singolo cliente: se la risposta è
   «impresa unica», serve un collegamento fra le anagrafiche;

> La soglia di avviso all'**80%** del plafond non è normativa, è una scelta
> operativa: ti va bene 80%?

---

## 2. Soglie di dimensione d'impresa — priorità **alta**

| Classe | ULA massimi | Fatturato massimo | Attivo di bilancio massimo | Confermi? |
|---|---|---|---|---|
| Micro | **10** | **2.000.000 €** | **2.000.000 €** | |

---

## 4. Settore de minimis dei bandi che seguiamo — priorità **alta**

| Bando che seguiamo | Settore de minimis | Massimale che ne deriva |
|---|---|---|
| | generale / agricoltura / pesca / SIEG | |
| | | |

---

## 7. Modalità degli scaglioni del compenso — priorità **alta**

| Modalità | Su 300.000 € |
|---|---|
| `on_total` | 12.000 € |
| `marginal` | 11.000 € |

Serve una riga: **quale delle due dicono i nostri mandati?** Si cambia dal
listino, senza rilasci.

---

## 9. Dove stanno i valori (per chi sviluppa)

| Cosa | Dove |
|---|---|
| Registro aiuti | `StateAidLedger` |
TESTO;
    }
}
