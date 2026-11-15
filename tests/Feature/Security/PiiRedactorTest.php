<?php

namespace Tests\Feature\Security;

use App\Services\Ai\PiiRedactor;
use App\Services\Ai\RedactionProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PiiRedactorTest extends TestCase
{
    private PiiRedactor $redactor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redactor = new PiiRedactor;
    }

    public function test_maschera_il_codice_fiscale_di_persona_fisica(): void
    {
        $result = $this->redactor->redact('Il legale rappresentante è RSSMRA80A01H501U, nato a Roma.');

        $this->assertStringNotContainsString('RSSMRA80A01H501U', $result->text);
        $this->assertStringContainsString('[CF_1]', $result->text);
        $this->assertSame('RSSMRA80A01H501U', $result->map['[CF_1]']);
    }

    public function test_non_maschera_la_partita_iva_ne_la_ragione_sociale(): void
    {
        $text = 'DBR Costruzioni Srl, partita IVA 03288020732, codice fiscale 03288020732.';

        $result = $this->redactor->redact($text);

        // La P.IVA serve al compito e non identifica una persona fisica.
        $this->assertStringContainsString('03288020732', $result->text);
        $this->assertStringContainsString('DBR Costruzioni Srl', $result->text);
        $this->assertFalse($result->hasRedactions());
    }

    #[DataProvider('numeriNonTelefonici')]
    public function test_non_confonde_altri_numeri_con_i_telefoni(string $text, string $value): void
    {
        $result = $this->redactor->redact($text);

        $this->assertStringContainsString(
            $value,
            $result->text,
            "'{$value}' non è un numero di telefono e non deve essere mascherato."
        );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function numeriNonTelefonici(): array
    {
        return [
            'partita IVA' => ['Partita IVA 03288020732 della holding.', '03288020732'],
            'protocollo' => ['Numero di protocollo 12345678901.', '12345678901'],
            'importo' => ['Investimento di 70000,00 euro.', '70000,00'],
            'anno' => ['Bilancio 2026 approvato.', '2026'],
        ];
    }

    public function test_maschera_i_telefoni_nei_formati_comuni(): void
    {
        $formati = [
            '+39 333 1234567',
            '333 1234567',
            '0994567890',
            '099 4567890',
            '+390994567890',
            '0039 333 1234567',
        ];

        foreach ($formati as $formato) {
            $result = $this->redactor->redact("Recapito: {$formato}.");

            $this->assertStringContainsString(
                '[TEL_1]',
                $result->text,
                "Il formato '{$formato}' non è stato riconosciuto come telefono."
            );
        }
    }

    public function test_maschera_iban_email_telefono_e_indirizzo(): void
    {
        $text = 'Bonifico su IT60X0542811101000000123456, contatti mario.rossi@example.com '
            .'e +39 333 1234567, residente in via Giuseppe Garibaldi 42.';

        $result = $this->redactor->redact($text);

        $this->assertStringNotContainsString('IT60X0542811101000000123456', $result->text);
        $this->assertStringNotContainsString('mario.rossi@example.com', $result->text);
        $this->assertStringNotContainsString('333 1234567', $result->text);
        $this->assertStringNotContainsString('Garibaldi 42', $result->text);

        $this->assertStringContainsString('[IBAN_1]', $result->text);
        $this->assertStringContainsString('[EMAIL_1]', $result->text);
        $this->assertStringContainsString('[TEL_1]', $result->text);
        $this->assertStringContainsString('[INDIRIZZO_1]', $result->text);
    }

    public function test_lo_stesso_valore_riceve_sempre_lo_stesso_segnaposto(): void
    {
        $text = 'Scrivere a tizio@example.com. In copia tizio@example.com e caio@example.com.';

        $result = $this->redactor->redact($text);

        $this->assertSame(2, $result->placeholderCount());
        $this->assertSame(2, substr_count($result->text, '[EMAIL_1]'));
        $this->assertSame(1, substr_count($result->text, '[EMAIL_2]'));
    }

    public function test_i_valori_reali_tornano_al_loro_posto(): void
    {
        $original = 'Contattare mario.rossi@example.com oppure al 333 1234567.';

        $result = $this->redactor->redact($original);

        // Simula una risposta del provider che cita i segnaposto.
        $risposta = 'Ho scritto a [EMAIL_1] e chiamato [TEL_1].';

        $restored = $result->restore($risposta);

        $this->assertStringContainsString('mario.rossi@example.com', $restored);
        $this->assertStringContainsString('333 1234567', $restored);
    }

    public function test_il_ripristino_non_confonde_segnaposto_a_due_cifre(): void
    {
        $emails = [];

        for ($i = 1; $i <= 12; $i++) {
            $emails[] = "utente{$i}@example.com";
        }

        $result = $this->redactor->redact(implode(' ', $emails));

        $this->assertSame(12, $result->placeholderCount());

        // [EMAIL_1] non deve intaccare [EMAIL_10].
        $restored = $result->restore('Vedi [EMAIL_10] e [EMAIL_1].');

        $this->assertStringContainsString('utente10@example.com', $restored);
        $this->assertStringContainsString('utente1@example.com', $restored);
        $this->assertStringNotContainsString('[EMAIL', $restored);
    }

    public function test_maschera_i_nomi_indicati_esplicitamente(): void
    {
        $profile = RedactionProfile::withoutNames(['Mario Rossi', 'Serena Bianchi']);

        $result = $this->redactor->redact(
            'Il processo è gestito da Mario Rossi con il supporto di Serena Bianchi.',
            $profile
        );

        $this->assertStringNotContainsString('Mario Rossi', $result->text);
        $this->assertStringNotContainsString('Serena Bianchi', $result->text);
        $this->assertSame(2, $result->counts['NOME']);
    }

    public function test_i_nomi_piu_lunghi_vengono_mascherati_per_primi(): void
    {
        $profile = RedactionProfile::withoutNames(['Mario', 'Mario Rossi Bianchi']);

        $result = $this->redactor->redact('Referente: Mario Rossi Bianchi.', $profile);

        // Senza l'ordinamento resterebbe "[NOME_1] Rossi Bianchi".
        $this->assertStringNotContainsString('Rossi Bianchi', $result->text);
    }

    public function test_senza_nomi_indicati_i_nomi_restano(): void
    {
        // Il profilo standard non prova a indovinare i nomi: confonderebbe
        // persone e ragioni sociali.
        $result = $this->redactor->redact('Referente: Mario Rossi.');

        $this->assertStringContainsString('Mario Rossi', $result->text);
    }

    public function test_il_profilo_con_recapiti_lascia_email_e_telefoni(): void
    {
        $result = $this->redactor->redact(
            'Scrivere a info@azienda.it, tel 0994567890, CF RSSMRA80A01H501U.',
            RedactionProfile::keepingContacts()
        );

        $this->assertStringContainsString('info@azienda.it', $result->text);
        $this->assertStringContainsString('0994567890', $result->text);
        // Il codice fiscale resta mascherato comunque.
        $this->assertStringNotContainsString('RSSMRA80A01H501U', $result->text);
    }

    public function test_maschera_i_numeri_di_documento(): void
    {
        $result = $this->redactor->redact('Carta d\'identità CA1234567 in corso di validità.');

        $this->assertStringNotContainsString('CA1234567', $result->text);
        $this->assertStringContainsString('[DOC_1]', $result->text);
    }

    public function test_piu_testi_condividono_la_stessa_mappa(): void
    {
        [$masked, $result] = $this->redactor->redactMany([
            'prompt' => 'Riferimento: mario@example.com',
            'system' => 'Rispondi a mario@example.com in italiano.',
        ]);

        // Stesso valore, stesso segnaposto in entrambi i pezzi.
        $this->assertSame(1, $result->placeholderCount());
        $this->assertStringContainsString('[EMAIL_1]', $masked['prompt']);
        $this->assertStringContainsString('[EMAIL_1]', $masked['system']);
    }

    public function test_un_testo_vuoto_non_produce_segnaposto(): void
    {
        $result = $this->redactor->redact('');

        $this->assertSame('', $result->text);
        $this->assertFalse($result->hasRedactions());
    }

    public function test_il_riepilogo_conta_senza_rivelare(): void
    {
        $result = $this->redactor->redact(
            'mario@example.com, luigi@example.com, CF RSSMRA80A01H501U'
        );

        $summary = $result->summary();

        $this->assertSame(2, $summary['EMAIL']);
        $this->assertSame(1, $summary['CF']);

        // Il riepilogo non contiene valori.
        $serialized = json_encode($summary, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('mario', $serialized);
        $this->assertStringNotContainsString('RSSMRA', $serialized);
    }
}
