<?php

namespace App\Http\Requests;

use App\Models\DocumentType;
use App\Rules\AvailableDocumentType;
use App\Rules\FourDigitYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Caricamento di un documento in archivio.
 *
 * La validazione del tipo MIME REALE e della dimensione sta nel service, non
 * qui: la regola `mimetypes` di Laravel userebbe comunque il contenuto, ma il
 * controllo deve valere anche per i caricamenti che non passano da questo
 * form (import da Drive, connettori futuri).
 */
class StoreClientDocumentRequest extends FormRequest
{
    /**
     * Chi puo' caricare.
     *
     * Qui e non nel controller: `authorize()` viene valutato PRIMA della
     * validazione, quindi un utente senza permesso riceve 403 invece di un
     * errore di validazione che gli farebbe credere di poter caricare.
     */
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        // Il cliente carica i propri documenti (la verifica di QUALE azienda
        // la fa `resource.access` sulla rotta). Lo staff solo con permesso di
        // scrittura: il viewer e' sola lettura.
        return $user->isClientUser() || $user->canWrite();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxKb = (int) config('finanza.documents.max_file_size_kb', 20480);

        return [
            'document_type_id' => ['required', 'integer', new AvailableDocumentType],
            'file' => ['required', 'file', 'max:'.$maxKb],
            'title' => ['nullable', 'string', 'max:255'],
            'reference_year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'document_date' => ['nullable', 'date', new FourDigitYear],

            /*
             * La scadenza trascritta dal documento.
             *
             * Si accetta solo per i tipi che scadono «sul documento»: per gli
             * altri la calcola il tipo, e lasciarla scrivere a mano
             * permetterebbe di allungare la validità di una visura a piacere.
             */
            'expires_at' => ['nullable', 'date', new FourDigitYear],

            /*
             * «Questo documento non ha scadenza», dichiarato.
             *
             * Serve per i casi veri: la sede in PROPRIETA' non ha una fine del
             * contratto, e un comodato puo' essere a tempo indeterminato.
             * Senza questa casella l'operatore era bloccato - o, peggio,
             * inventava una data per far passare il modulo, che e' il modo
             * piu' rapido per avere in archivio una scadenza falsa.
             *
             * E' una dichiarazione esplicita e non il valore di partenza: il
             * campo vuoto resta un errore, perche' la svista deve fermarsi
             * qui.
             */
            'has_no_expiry' => ['nullable', 'boolean'],

            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $typeId = $this->input('document_type_id');

            if (! is_numeric($typeId)) {
                return;
            }

            $type = DocumentType::query()->find((int) $typeId);

            if ($type === null) {
                return;
            }

            // Un bilancio senza anno non si ritrova e non si può confrontare
            // con quello dell'anno prima.
            if ($type->requires_year && ! is_numeric($this->input('reference_year'))) {
                $validator->errors()->add(
                    'reference_year',
                    "Per «{$type->name}» serve l'anno di riferimento."
                );
            }

            /*
             * La scadenza stampata sul documento va chiesta, non dedotta.
             *
             * Il documento d'identità e il titolo di disponibilità della sede
             * hanno la data sopra, e nessuna formula la conosce. Senza questo
             * controllo venivano archiviati senza scadenza, cioè come eterni:
             * il requisito risultava soddisfatto e la pratica partiva con una
             * carta scaduta. Nessun errore a video, e il problema emergeva in
             * istruttoria.
             */
            if ($type->expiresOnDocument()
                && blank($this->input('expires_at'))
                && ! $this->boolean('has_no_expiry')) {
                $validator->errors()->add(
                    'expires_at',
                    "«{$type->name}» ha la scadenza scritta sopra: trascrivila, "
                        .'altrimenti il documento risulterebbe valido per sempre. Se '
                        .'davvero non scade (sede in proprieta, durata indeterminata), '
                        .'dichiaralo con la casella accanto.'
                );
            }

            // Un tipo che scade a giorni, senza data del documento, non ha
            // scadenza calcolabile: il riuso fra pratiche non potrebbe
            // funzionare, e il documento risulterebbe valido per sempre.
            if ($type->expires()
                && ! $type->expiresOnDocument()
                && $this->input('document_date') === null) {
                $validator->errors()->add(
                    'document_date',
                    "«{$type->name}» ha una validità di {$type->default_validity_days} giorni: "
                        .'indica la data del documento, altrimenti non si può calcolare la scadenza.'
                );
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'document_type_id' => 'tipo di documento',
            'file' => 'file',
            'reference_year' => 'anno di riferimento',
            'document_date' => 'data del documento',
            'expires_at' => 'data di scadenza',
        ];
    }
}
