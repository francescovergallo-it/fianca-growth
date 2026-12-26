<?php

namespace App\Services\Grants\Reading;

use App\Enums\AidForm;
use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Enums\GrantPhase;
use App\Enums\NeedCategory;
use App\Models\DocumentType;
use App\Models\GrantProgram;
use App\Models\TechnologyPartner;
use App\Services\Grants\Fit\OwnershipMatch;
use App\Support\ItalianNumber;
use BackedEnum;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * I campi del bando che si leggono dai documenti: che forma hanno, quando un
 * valore è accettabile e come si mostra.
 *
 * Il modello propone, qui si controlla: un valore che non passa di qui non
 * arriva mai sul bando.
 */
class GrantFieldCatalog
{
    public const GROUPS = [
        'generale' => 'Il bando',
        'tempi' => 'Date e modalità',
        'destinatari' => 'Chi può partecipare',
        'importi' => 'Importi e intensità',
        'spese' => 'Spese',
        'documenti' => 'Documenti per la domanda',
        'rendicontazione' => 'Rendicontazione',
        'classificazione' => 'Bisogni e tag',
    ];

    /** @var array<string, array{0: string, 1: string, 2: string, 3: string}> nome, gruppo, tipo, istruzione per il modello */
    private const FIELDS = [
        'name' => ['Titolo', 'generale', 'line', 'titolo ufficiale del bando'],
        'funding_entity' => ['Ente', 'generale', 'line', 'ente che eroga l\'agevolazione'],
        'edition' => ['Edizione', 'generale', 'line', 'anno o numero dell\'edizione, se scritto'],
        'measure' => ['Misura o linea', 'generale', 'line', 'misura, azione, linea di intervento o programma'],
        'description' => ['Oggetto', 'generale', 'text', 'finalità e oggetto in due o tre frasi'],
        'territory' => ['Territorio', 'generale', 'line', 'area ammessa, per nome (regione, provincia, comuni)'],
        'territory_level' => ['Ambito territoriale', 'generale', 'choice', 'ambito dell\'area ammessa'],
        'aid_scheme' => ['Regime di aiuto', 'generale', 'choice', 'regime di aiuto dichiarato'],
        'aid_forms' => ['Forma dell\'agevolazione', 'generale', 'choices', 'forma dell\'agevolazione'],

        'window_opens_at' => ['Apertura', 'tempi', 'date', 'primo giorno per presentare la domanda'],
        'window_closes_at' => ['Scadenza', 'tempi', 'date', 'ultimo giorno per presentare la domanda; ometti se si chiude solo a esaurimento fondi'],
        'window_closes_time' => ['Ora di scadenza', 'tempi', 'time', 'ora di chiusura dell\'ultimo giorno, HH:MM'],
        'selection_mode' => ['Modalità', 'tempi', 'choice', 'come si selezionano le domande'],

        'beneficiaries' => ['Beneficiari', 'destinatari', 'text', 'chi può partecipare e con quali requisiti'],
        'eligible_company_sizes' => ['Dimensione dell\'impresa', 'destinatari', 'choices', 'dimensioni d\'impresa ammesse'],
        'ownership_requirements' => ['Imprese giovanili e femminili', 'destinatari', 'choices', 'SOLO se il testo parla di imprese giovanili o femminili: giovanile o femminile se possono partecipare solo quelle (tutte e due se è ammessa l\'una o l\'altra); giovanile_premiale o femminile_premiale se hanno punteggio, riserva di fondi o un aiuto più alto; non_richiesto se sono solo nominate. Altrimenti ometti'],
        'ateco_included' => ['ATECO ammessi', 'destinatari', 'ateco', 'elenco COMPLETO dei codici ATECO ammessi, solo numerici (es. "10.71"), leggendo tutte le pagine della tabella; se di una divisione sono ammessi solo alcuni codici scrivi quei codici, non la divisione; per le sezioni scrivi la lettera'],
        'ateco_excluded' => ['ATECO esclusi', 'destinatari', 'ateco', 'elenco dei codici ATECO che il testo dichiara esclusi o non ammissibili, solo numerici; per le sezioni scrivi la lettera. NON quelli ammessi a certe condizioni'],

        'total_budget' => ['Dotazione', 'importi', 'money', 'risorse totali del bando, NON l\'importo per impresa'],
        'min_investment_amount' => ['Investimento minimo', 'importi', 'money', 'spesa o investimento minimo del progetto, NON il contributo. Se l\'importo cambia con la dimensione o il tipo d\'impresa, una voce per ogni importo con valore {"amount": euro, "condition": "a chi vale"}'],
        'max_investment_amount' => ['Investimento massimo', 'importi', 'money', 'spesa o investimento massimo del progetto, NON il contributo. Se l\'importo cambia con la dimensione o il tipo d\'impresa, una voce per ogni importo con valore {"amount": euro, "condition": "a chi vale"}'],
        'min_aid_amount' => ['Contributo minimo', 'importi', 'money', 'agevolazione minima per impresa o domanda, NON la spesa minima; ometti se non è scritta. Se l\'importo cambia con la dimensione o il tipo d\'impresa, una voce per ogni importo con valore {"amount": euro, "condition": "a chi vale"}'],
        'max_aid_amount' => ['Contributo massimo', 'importi', 'money', 'agevolazione massima per impresa o domanda, NON la spesa ammissibile. Se l\'importo cambia con la dimensione o il tipo d\'impresa, una voce per ogni importo con valore {"amount": euro, "condition": "a chi vale"}'],
        'aid_intensities' => ['Intensità', 'importi', 'intensities', 'una voce per ogni percentuale di aiuto, una volta sola e dalla regola, MAI da un esempio di calcolo: {"percentage": numero|null, "max_amount": euro|null, "company_size": "micro|piccola|media|grande"|null, "chapter": "nome del capitolo di spesa a cui si limita"|null, "notes": "condizioni"|null}'],

        'expense_categories' => ['Capitoli di spesa', 'spese', 'chapters', 'una voce per ogni categoria di spesa ammissibile: {"name": "...", "description": "..."|null, "min_share_percent": numero|null, "max_share_percent": numero|null, "min_amount": euro|null, "max_amount": euro|null}. Un limite che vale solo per una parte (per esempio il suolo) va su una voce sua, con quel nome. Un tasso forfettario NON è un minimo né un massimo: scrivilo in description'],
        'cumulation_notes' => ['Cumulabilità', 'importi', 'text', 'se e con quali altri aiuti si può cumulare, SOLO se il testo lo dice'],

        'excluded_expenses' => ['Spese non ammesse', 'spese', 'text', 'spese escluse, in elenco breve'],

        'document_requirements' => ['Documenti richiesti', 'documenti', 'requirements', 'una voce per ogni documento da allegare alla domanda: {"title": "nome del documento", "type": "codice dall\'elenco TIPI DOCUMENTO"|null, "mandatory": true|false, "notes": "condizioni"|null}'],

        'requires_cup_in_invoice' => ['CUP in fattura', 'rendicontazione', 'bool', 'true se le fatture o i giustificativi di spesa devono riportare il CUP; false SOLO se è scritto che non serve, altrimenti ometti'],
        'requires_cup_in_payment_reason' => ['CUP nella causale del bonifico', 'rendicontazione', 'bool', 'true se la causale del pagamento deve riportare il CUP; false SOLO se è scritto che non serve, altrimenti ometti'],
        'requires_cig' => ['CIG richiesto', 'rendicontazione', 'bool', 'true se è richiesto il CIG; false SOLO se è scritto che non serve, altrimenti ometti'],
        'partial_payment_reporting' => ['Spese pagate in parte', 'rendicontazione', 'choice', 'se una spesa pagata in parte si rendiconta'],
        'sworn_appraisal' => ['Perizia giurata', 'rendicontazione', 'choice', 'se serve una perizia giurata o asseverata: {"value": una delle scelte, "condition": "per quali spese, beni o casi serve, con le parole del documento"|null}. Una voce per ogni caso diverso'],
        'requires_supplier_release' => ['Liberatoria del fornitore', 'rendicontazione', 'bool', 'true se servono le liberatorie o quietanze liberatorie dei fornitori, anche se lo chiede solo un allegato o un modulo; false SOLO se è scritto che non servono, altrimenti ometti'],
        'incentive_reference_event' => ['Avvio delle spese', 'rendicontazione', 'choice', 'da quale evento le spese sono ammissibili; ometti se è una data fissa e scrivila in reporting_rules'],
        'reporting_rules' => ['Regole di rendicontazione', 'rendicontazione', 'text', 'termini, modalità di pagamento ammesse, quietanze, SAL, conservazione'],

        'need_categories' => ['Bisogni', 'classificazione', 'terms', 'un bisogno per voce, SOLO chiavi dell\'elenco BISOGNI'],
        'tags' => ['Tag', 'classificazione', 'terms', 'un tag per voce, preferisci l\'elenco TAG; un termine nuovo solo se è un tema centrale del bando'],
    ];

    /** Gli importi che un bando può differenziare per tipo d'impresa. */
    private const VARIABLE_AMOUNTS = ['min_investment_amount', 'max_investment_amount', 'min_aid_amount', 'max_aid_amount'];

    /** Testi che più documenti completano a vicenda: l'Avviso e i suoi allegati. */
    private const SHARED_TEXTS = ['beneficiaries', 'cumulation_notes', 'excluded_expenses', 'reporting_rules'];

    /** Chi può essere nominato accanto a un importo. */
    private const COMPANY_KINDS = [
        'micro' => '/(*UCP)\\bmicro/iu', 'piccola' => '/(*UCP)\\bpiccol[ae]\\b/iu', 'media' => '/(*UCP)\\bmedi[ae]\\b(?=[^.;]{0,40}(impres|dimension|$))/iu',
        'grande' => '/(*UCP)\\bgrand[ei]\\b(?=[^.;]{0,40}(impres|dimension|$))/iu', 'startup' => '/(*UCP)\\bstart.?up\\b/iu', 'innovativa' => '/(*UCP)\\binnovativ[ae]\\b/iu',
    ];

    private const FLAT_RATE = '/(*UCP)\\b(forfett|forfait)/iu';

    private const ROW_TYPES = ['chapters', 'intensities', 'requirements', 'terms'];

    private const PARTIAL = ['pro_quota' => 'Si rendiconta la quota pagata', 'none' => 'Solo quando è pagata per intero'];

    /** Fin qui Growth usa i valori predefiniti: non sono scelte di nessuno. */
    private const DEFAULTS = ['aid_scheme' => 'not_applicable', 'partial_payment_reporting' => 'none'];

    /** Gli obblighi che si possono negare, e di che cosa deve parlare il passaggio che li nega. */
    private const DENIALS = [
        'requires_cup_in_invoice' => '/(*UCP)\b(cup|codice\s+unico)\b/iu',
        'requires_cup_in_payment_reason' => '/(*UCP)\b(cup|codice\s+unico)\b/iu',
        'requires_cig' => '/(*UCP)\b(cig|codice\s+identificativo)\b/iu',
        'requires_supplier_release' => '/(*UCP)liberatori/iu',
        'sworn_appraisal' => '/(*UCP)(perizi|asseverat|giurat)/iu',
    ];

    /** Non basta un «non»: «le fatture senza CUP non sono ammesse» dice il contrario. */
    private const NEGATION = '/(*UCP)(\bnon\s+(\w+\s+){0,3}(richiest|necessari|obbligator|previst|dovut|serv|occorr|tenut|applic)|\bnessun\w*\s+obblig|\bsenza\s+(l.)?obblig|\besent|\besoner|\bfacoltativ)/iu';

    private const EXCLUSION = '/(*UCP)(\besclus|\besclud|inammissibil|\bvietat|\bnon\s+(\w+\s+){0,3}(ammess|ammissibil|finanziabil|agevolabil|finanziat|possono|può))/iu';

    /** @var array<string, string>|null codice => nome */
    private ?array $documentTypes = null;

    /** @var array<int, string>|null */
    private ?array $tags = null;

    /** @return array<int, string> */
    public function keys(?string ...$groups): array
    {
        return array_keys(array_filter(self::FIELDS, fn (array $field): bool => $groups === [] || in_array($field[1], $groups, true)));
    }

    public function has(string $key): bool
    {
        return isset(self::FIELDS[$key]);
    }

    public function label(string $key): string
    {
        return self::FIELDS[$key][0];
    }

    public function group(string $key): string
    {
        return self::FIELDS[$key][1];
    }

    public function type(string $key): string
    {
        return self::FIELDS[$key][2];
    }

    /** Un elenco di voci, ognuna con la sua fonte. */
    public function isRows(string $key): bool
    {
        return in_array($this->type($key), self::ROW_TYPES, true);
    }

    /** La domanda al modello per questo campo. */
    public function instruction(string $key): string
    {
        $format = match ($this->type($key)) {
            'date' => 'data AAAA-MM-GG',
            'time' => 'ora HH:MM',
            'money' => 'numero in euro, senza simboli',
            'bool' => 'true o false',
            'choice' => 'uno fra '.implode(', ', array_map(strval(...), array_keys($this->options($key)))),
            'choices' => 'elenco, fra '.implode(', ', array_map(strval(...), array_keys($this->options($key)))),
            'ateco' => 'elenco di testi',
            'line', 'text', 'terms' => 'testo',
            default => 'oggetto',
        };

        return sprintf('- %s (%s): %s', $key, $format, self::FIELDS[$key][3]);
    }

    /** @return array<string, string> */
    public function options(string $key): array
    {
        return match ($key) {
            'territory_level' => GrantProgram::TERRITORY_LEVELS,
            'selection_mode' => GrantProgram::SELECTION_MODES,
            'aid_scheme' => AidScheme::options(),
            'aid_forms' => AidForm::options(),
            'eligible_company_sizes' => CompanySizeClass::options(),
            'ownership_requirements' => GrantProgram::OWNERSHIP,
            'partial_payment_reporting' => self::PARTIAL,
            'sworn_appraisal' => GrantProgram::APPRAISALS,
            'incentive_reference_event' => array_diff_key(GrantProgram::INCENTIVE_EVENTS, [GrantProgram::INCENTIVE_FROM_FIXED_DATE => true]),
            'need_categories' => NeedCategory::options(),
            default => [],
        };
    }

    /** @return array<string, string> codice => nome */
    public function documentTypes(): array
    {
        return $this->documentTypes ??= DocumentType::query()->active()->orderBy('sort_order')->pluck('name', 'code')->all();
    }

    /**
     * I tag della piattaforma: quelli già approvati su bandi e partner.
     *
     * @return array<int, string>
     */
    public function platformTags(): array
    {
        return $this->tags ??= collect([
            ...GrantProgram::query()->whereNotNull('tags')->get(['id', 'tags'])->pluck('tags')->all(),
            ...TechnologyPartner::query()->whereNotNull('tags')->get(['id', 'tags'])->pluck('tags')->all(),
        ])->flatten()->map(fn (mixed $tag): string => $this->term($tag))->filter()->unique()->sort()->values()->all();
    }

    /**
     * Controlla e mette in forma un valore. `value` è null se non si può usare,
     * e `issue` dice perché.
     *
     * @return array{value: mixed, issue: string|null}
     */
    public function normalize(string $key, mixed $raw): array
    {
        $type = $this->type($key);

        if ($type === 'ateco' && is_string($raw)) {
            $raw = preg_split('/[\s,;]+/', trim($raw), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        }

        if ($key === 'sworn_appraisal' && is_array($raw)) {
            $raw = $raw['value'] ?? null;
        }

        $value = match ($type) {
            'line' => $this->line($raw, in_array($key, ['edition'], true) ? 100 : 255),
            'text' => $this->text($raw),
            'date' => $this->date($raw),
            'time' => is_string($raw) && preg_match('/^([01]\d|2[0-3])[:.]([0-5]\d)$/', trim($raw), $m) === 1 ? $m[1].':'.$m[2] : null,
            'money' => $this->money(is_array($raw) ? ($raw['amount'] ?? null) : $raw),
            'bool' => is_bool($raw) ? $raw : match (is_scalar($raw) ? mb_strtolower(trim((string) $raw)) : null) {
                'true', '1', 'si', 'sì' => true,
                'false', '0', 'no' => false,
                default => null,
            },
            'choice' => is_string($raw) && isset($this->options($key)[$raw]) ? $raw : null,
            'choices' => $this->choices($key, $raw),
            'ateco' => $this->ateco($raw),
            'terms' => $key === 'need_categories'
                ? (is_string($raw) && isset($this->options($key)[$raw]) ? $raw : null)
                : ($this->term($raw) ?: null),
            'chapters' => $this->chapter($raw),
            'intensities' => $this->intensity($raw),
            'requirements' => $this->requirement($raw),
            default => null,
        };

        $issue = null;

        if ($value === null && is_array($raw) && ! array_is_list($raw)) {
            $issue = $this->incomplete($type, $raw);
        } elseif ($value === null) {
            $issue = sprintf('Ho trovato «%s», ma non è %s.', Str::limit($this->rawText($raw), 80), match ($type) {
                'date' => 'una data valida',
                'time' => 'un\'ora valida',
                'money' => 'un importo valido',
                'ateco' => 'un codice ATECO numerico: scrivi i codici al posto della sezione',
                'choice', 'choices' => 'una delle scelte previste',
                default => 'un valore utilizzabile',
            });
        } elseif ($type === 'ateco' && is_array($raw) && count($value) < count(array_unique(array_filter($raw, is_scalar(...)), SORT_REGULAR))) {
            $issue = 'L\'elenco contiene anche sezioni o codici non validi: qui restano solo i codici numerici. Controlla e completa.';
        } elseif (in_array($type, ['chapters', 'intensities'], true)) {
            $issue = $this->rowIssue($value);
        }

        return ['value' => $value, 'issue' => $issue];
    }

    /**
     * Un passaggio trovato nel PDF non basta: deve anche dire quel valore.
     * Qui si controllano i casi in cui sbagliare costa di più, cioè i «no» e
     * le esclusioni.
     *
     * @return string|null il dubbio, o null se il passaggio regge
     */
    public function doubt(string $key, mixed $value, string $passage): ?string
    {
        if ($this->isDenial($key, $value)) {
            return preg_match(self::DENIALS[$key], $passage) === 1 && preg_match(self::NEGATION, $passage) === 1
                ? null
                : 'Il passaggio citato non dice che non serve: apri la pagina e controlla.';
        }

        if ($key === 'sworn_appraisal' && preg_match(self::DENIALS[$key], $passage) !== 1) {
            return 'Il passaggio citato non parla di perizia: apri la pagina e controlla.';
        }

        if ($key === 'ownership_requirements') {
            $said = OwnershipMatch::mentioned($passage);
            $kinds = array_unique(array_map(fn (string $one): string => explode('_', $one)[0], array_diff((array) $value, ['non_richiesto'])));

            return array_diff($kinds, $said) !== [] ? 'Il passaggio citato non parla di imprese giovanili o femminili: apri la pagina e controlla.' : null;
        }

        if ($this->canVary($key)) {
            // Se nomina tutte le imprese l'importo è uno solo.
            $kinds = count($this->companyKinds($passage));

            return $kinds > 0 && $kinds < 3 && preg_match('/(*UCP)\\bm?pmi\\b/iu', $passage) !== 1
                ? 'Il passaggio citato parla solo di alcune imprese: per le altre l\'importo può essere diverso.'
                : null;
        }

        if ($this->type($key) === 'chapters') {
            return $this->shareDoubt($value, $passage);
        }

        return $key === 'ateco_excluded' && preg_match(self::EXCLUSION, $passage) !== 1
            ? 'Il passaggio citato non dice che questi codici sono esclusi: apri la pagina e controlla.'
            : null;
    }

    /** Un elenco di scelte: più proposte si sommano, non si escludono. */
    public function isSet(string $key): bool
    {
        return in_array($this->type($key), ['choices', 'ateco'], true);
    }

    /** Più proposte possono valere insieme: un elenco, o un testo sparso in più documenti. */
    public function adds(string $key): bool
    {
        return $this->isSet($key) || in_array($key, self::SHARED_TEXTS, true);
    }

    /**
     * Le proposte messe insieme, nell'ordine dell'elenco.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return ($key is 'ateco_included'|'ateco_excluded'|'eligible_company_sizes'|'ownership_requirements'|'aid_forms' ? array<int, string> : array<int, string>|string)
     */
    public function union(string $key, array $candidates): array|string
    {
        if (! $this->isSet($key)) {
            return collect($candidates)->pluck('value')->unique(fn (string $text): string => $this->canonical($key, $text))->implode("\n");
        }

        $values = array_values(array_unique(array_merge(...array_map(fn (array $candidate): array => (array) $candidate['value'], array_values($candidates)))));

        return $this->type($key) === 'choices' ? array_values(array_intersect(array_keys($this->options($key)), $values)) : $values;
    }

    /** L'importo può valere solo per alcune imprese. */
    public function canVary(string $key): bool
    {
        return in_array($key, self::VARIABLE_AMOUNTS, true);
    }

    /** A chi vale l'importo, se il documento lo differenzia; per la perizia, che cosa riguarda. */
    public function condition(string $key, mixed $raw): ?string
    {
        if ($key === 'sworn_appraisal') {
            return is_array($raw) ? $this->limited($raw['condition'] ?? null, 1000) : null;
        }

        return $this->canVary($key) && is_array($raw) ? $this->line($raw['condition'] ?? null, 200) : null;
    }

    /** Due condizioni che nominano le stesse imprese sono la stessa, comunque siano scritte. */
    public function conditionKey(?string $condition): string
    {
        return $condition === null ? '' : (implode('+', $this->companyKinds($condition)) ?: Str::slug($condition));
    }

    /**
     * Il valore che non lascia fuori nessuno: il massimo più alto, il minimo più basso.
     *
     * @param  array<int, float|int>  $values
     */
    public function widest(string $key, array $values): float
    {
        return (float) (str_starts_with($key, 'min_') ? min($values) : max($values));
    }

    /** @param  array<int, array<string, mixed>>  $candidates */
    public function amountNote(string $key, array $candidates): string
    {
        return $this->label($key).': '.implode('; ', array_map(
            fn (array $candidate): string => $this->euro($candidate['value']).' ('.$candidate['condition'].')', $candidates
        )).'.';
    }

    /** La riga sulla scheda che dice a chi valgono gli altri importi, o per che cosa serve la perizia. */
    public function noteFor(GrantProgram $program, string $key): ?string
    {
        if ($key === 'sworn_appraisal') {
            return $this->needsPurpose($key, $program->sworn_appraisal) ? $program->sworn_appraisal_condition : null;
        }

        return $this->canVary($key)
            ? collect(explode("\n", (string) $program->amount_notes))->first(fn (string $line): bool => str_starts_with($line, $this->label($key).': '))
            : null;
    }

    /** @return array<int, string> */
    private function companyKinds(string $text): array
    {
        return array_keys(array_filter(self::COMPANY_KINDS, fn (string $pattern): bool => preg_match($pattern, $text) === 1));
    }

    /** @param  array<string, mixed>  $value */
    private function shareDoubt(array $value, string $passage): ?string
    {
        $shares = array_filter([$value['min_share_percent'], $value['max_share_percent']], fn (?float $share): bool => $share !== null);

        if ($shares === []) {
            return null;
        }

        if (preg_match(self::FLAT_RATE, $value['name'].' '.$value['description'].' '.$passage) === 1) {
            return 'È un tasso forfettario, non un minimo né un massimo: aggiungi il capitolo dal modulo del bando, senza limite.';
        }

        foreach ($shares as $share) {
            $number = $this->number($share);
            $zeros = str_contains($number, ',') ? '0*' : '(?:[,.]0+)?';

            if (preg_match('/(?<![\d,.])'.str_replace(',', '[,.]', $number).$zeros.'(?![\d]|[,.]\d)/u', $passage) !== 1) {
                return 'Il passaggio citato non riporta il '.$number.'%: apri la pagina e controlla.';
            }
        }

        if ($value['min_share_percent'] !== null && preg_match('/(*UCP)(almeno|minim|inferior|superior)/iu', $passage) !== 1) {
            return 'Il passaggio citato non dice che è un minimo: apri la pagina e controlla.';
        }

        $stems = ReadingEvidence::stems($value['name']);
        $named = array_filter($stems, fn (string $stem): bool => str_contains(Str::slug($passage), $stem));

        return $stems !== [] && count($named) < count($stems) * 0.6
            ? 'Il passaggio citato non nomina questo capitolo: il limite può valere solo per una sua parte. Apri la pagina e controlla.'
            : null;
    }

    /** Dire che serve una perizia non basta: va detto per che cosa. */
    public function needsPurpose(string $key, mixed $value): bool
    {
        return $key === 'sworn_appraisal' && in_array($value, [GrantProgram::APPRAISAL_REQUIRED, GrantProgram::APPRAISAL_CONDITIONAL], true);
    }

    /**
     * Le letture già fatte possono avere salvato la voce così come arrivava
     * dal modello: qui torna leggibile.
     *
     * @param  array<int, string>  $chapters  nomi già noti, per completare quelli tagliati
     */
    public function readableIssue(?string $issue, array $chapters = []): ?string
    {
        return $issue === null ? null : preg_replace_callback(
            '/Ho trovato «(\{.*?)», ma non è un valore utilizzabile\./us',
            function (array $match) use ($chapters): string {
                preg_match('/"(?:chapter|name|title)":"([^"]*)/u', $match[1], $name);
                $name = $name[1] ?? '';

                if (str_ends_with($name, '...')) {
                    $start = rtrim($name, '.');
                    $name = collect($chapters)->first(fn (string $known): bool => Str::startsWith(mb_strtolower($known), mb_strtolower($start))) ?? $start.'…';
                }

                return $this->incomplete(str_contains($match[1], '"percentage"') ? 'intensities' : '', ['chapter' => $name]);
            }, $issue
        );
    }

    /**
     * Una voce trovata ma incompleta, detta con le parole di una persona.
     *
     * @param  array<string, mixed>  $raw
     */
    private function incomplete(string $type, array $raw): string
    {
        $name = $this->line($raw['chapter'] ?? $raw['name'] ?? $raw['title'] ?? null, 80);
        $notes = $this->line($raw['notes'] ?? $raw['description'] ?? null, 140);

        return 'C\'è una voce'.($name === null ? '' : ' su «'.$name.'»')
            .($type === 'intensities' ? ' senza percentuale né importo' : ' incompleta')
            .($notes === null ? '' : ' («'.$notes.'»)')
            .': apri la pagina e, se serve, '.($type === 'money' ? 'scrivi tu il valore.' : 'aggiungila dal modulo del bando.');
    }

    /** Il valore dice che un obbligo non c'è. */
    public function isDenial(string $key, mixed $value): bool
    {
        return isset(self::DENIALS[$key]) && in_array($value, [false, GrantProgram::APPRAISAL_NOT_REQUIRED], true);
    }

    /** Che cosa identifica una voce: due voci con la stessa chiave parlano della stessa cosa. */
    public function rowKey(string $key, mixed $value): string
    {
        return match ($this->type($key)) {
            'chapters' => Str::slug($value['name']),
            'intensities' => Str::slug((string) $value['chapter']).'|'.$value['company_size'].'|'.Str::slug((string) ($value['notes'] ?? '')),
            'requirements' => $value['type'] !== null && $value['type'] !== 'altro' ? $value['type'] : Str::slug($value['title']),
            'terms' => (string) $value,
            default => '',
        };
    }

    /** Due valori uguali danno lo stesso testo, comunque siano scritti. */
    public function canonical(string $key, mixed $value): string
    {
        if ($this->type($key) === 'chapters' || $this->type($key) === 'requirements') {
            // Descrizioni e note non cambiano la regola.
            unset($value['description'], $value['notes']);

            if (isset($value['type'])) {
                unset($value['title']);
            }

            if (isset($value['name'])) {
                $value['name'] = Str::slug($value['name']);
            }
        }

        if (is_array($value) && array_is_list($value)) {
            sort($value);
        }

        return is_string($value)
            ? (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(trim($value)))
            : (string) json_encode($value);
    }

    /** Il valore come lo legge una persona. */
    public function display(string $key, mixed $value): string
    {
        $options = $this->options($key);

        return match ($this->type($key)) {
            'date' => Carbon::parse($value)->format('d/m/Y'),
            'money' => $this->euro($value),
            'bool' => $value ? 'Sì' : 'No',
            'choice' => $options[$value] ?? (string) $value,
            'choices' => implode(', ', array_map(fn (string $item): string => $options[$item] ?? $item, $value)),
            'ateco' => implode(', ', $value),
            'terms' => $options[$value] ?? (string) $value,
            'chapters' => $value['name'].$this->limits($value),
            'intensities' => $this->intensityText($value),
            'requirements' => $value['title'].($value['mandatory'] ? '' : ' (facoltativo)').(filled($value['notes']) ? ' — '.$value['notes'] : ''),
            default => (string) $value,
        };
    }

    /**
     * Quello che c'è adesso sul bando, nella stessa forma. Null se è vuoto.
     *
     * Per gli elenchi torna le voci.
     */
    public function current(GrantProgram $program, string $key): mixed
    {
        $value = match ($this->type($key)) {
            'date' => $program->getAttribute($key)?->toDateString(),
            'chapters' => $program->expenseCategories->where('is_active', true)->map(fn ($row): array => [
                'name' => $row->name, 'description' => $row->description,
                'min_share_percent' => $this->float($row->min_share_percent), 'max_share_percent' => $this->float($row->max_share_percent),
                'min_amount' => $this->float($row->min_amount), 'max_amount' => $this->float($row->max_amount),
            ])->values()->all(),
            'intensities' => $program->aidIntensities->map(fn ($row): array => [
                'percentage' => $this->float($row->percentage), 'max_amount' => $this->float($row->max_amount),
                'company_size' => $row->company_size?->value, 'chapter' => $row->expenseCategory?->name, 'notes' => $row->notes,
            ])->values()->all(),
            'requirements' => $program->documentRequirements
                ->filter(fn ($row): bool => $row->is_active && $row->phase->current() === GrantPhase::Application)
                ->unique('document_type_id')
                ->map(fn ($row): array => [
                    'title' => (string) $row->documentType?->name, 'type' => $row->documentType?->code,
                    'mandatory' => $row->is_mandatory, 'notes' => $row->client_instructions,
                ])->values()->all(),
            default => $program->getAttribute($key),
        };

        $value = $value instanceof BackedEnum ? $value->value : $value;

        return $value === [] || $value === '' ? null : $value;
    }

    /** Il valore del bando è quello di partenza, che nessuno ha scelto. */
    public function isDefault(string $key, mixed $value): bool
    {
        return isset(self::DEFAULTS[$key]) && self::DEFAULTS[$key] === $value;
    }

    private function line(mixed $raw, int $max): ?string
    {
        $value = is_scalar($raw) && ! is_bool($raw) ? trim((string) preg_replace('/\s+/u', ' ', (string) $raw)) : '';

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private function text(mixed $raw): ?string
    {
        $value = is_array($raw) && array_is_list($raw) ? implode("\n", array_filter($raw, is_scalar(...))) : $raw;
        $value = is_scalar($value) && ! is_bool($value) ? trim((string) $value) : '';

        return $value === '' ? null : mb_substr($value, 0, 5000);
    }

    private function date(mixed $raw): ?string
    {
        $raw = is_string($raw) ? trim($raw) : '';

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) === 1) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/.](\d{1,2})[/.](\d{4})$#', $raw, $m) === 1) {
            [$year, $month, $day] = [(int) $m[3], (int) $m[2], (int) $m[1]];
        } else {
            return null;
        }

        return checkdate($month, $day, $year) && $year >= 2000 && $year <= 2100
            ? sprintf('%04d-%02d-%02d', $year, $month, $day)
            : null;
    }

    private function money(mixed $raw): ?float
    {
        $value = ItalianNumber::toDecimalString($raw);

        return is_numeric($value) && (float) $value >= 0 && (float) $value < 1_000_000_000_000 ? round((float) $value, 2) : null;
    }

    private function percent(mixed $raw): ?float
    {
        $value = is_string($raw) ? str_replace([' ', '%', ','], ['', '', '.'], $raw) : $raw;

        return is_numeric($value) && (float) $value >= 0 && (float) $value <= 100 ? round((float) $value, 2) : null;
    }

    /** @return array<int, string>|null */
    private function choices(string $key, mixed $raw): ?array
    {
        $allowed = array_keys($this->options($key));
        $value = array_values(array_intersect($allowed, array_filter((array) $raw, is_string(...))));

        return $value === [] ? null : $value;
    }

    /** @return array<int, string>|null */
    private function ateco(mixed $raw): ?array
    {
        $valid = [];

        foreach ((array) $raw as $code) {
            $code = is_scalar($code) ? trim((string) $code) : '';

            if (preg_match('/^\d{2}(\.\d{1,2}(\.\d{1,2})?)?$/', $code) === 1) {
                $valid[] = $code;
            }
        }

        return $valid === [] ? null : array_values(array_unique($valid));
    }

    private function term(mixed $raw): string
    {
        return mb_strtolower((string) $this->line($raw, 60));
    }

    /** @return array<string, mixed>|null */
    private function chapter(mixed $raw): ?array
    {
        $name = is_array($raw) ? $this->line($raw['name'] ?? null, 255) : null;

        return $name === null || Str::slug($name) === '' ? null : [
            'name' => $name,
            'description' => $this->limited($raw['description'] ?? null, 2000),
            'min_share_percent' => $this->percent($raw['min_share_percent'] ?? null),
            'max_share_percent' => $this->percent($raw['max_share_percent'] ?? null),
            'min_amount' => $this->money($raw['min_amount'] ?? null),
            'max_amount' => $this->money($raw['max_amount'] ?? null),
        ];
    }

    /** @return array<string, mixed>|null */
    private function intensity(mixed $raw): ?array
    {
        if (! is_array($raw)) {
            return null;
        }

        $percentage = $this->percent($raw['percentage'] ?? null);
        $amount = $this->money($raw['max_amount'] ?? null);
        $size = $raw['company_size'] ?? null;

        return $percentage === null && $amount === null ? null : [
            'percentage' => $percentage,
            'max_amount' => $amount,
            'company_size' => is_string($size) && isset(CompanySizeClass::options()[$size]) ? $size : null,
            'chapter' => $this->line($raw['chapter'] ?? null, 255),
            'notes' => $this->limited($raw['notes'] ?? null, 2000),
        ];
    }

    /** @return array<string, mixed>|null */
    private function requirement(mixed $raw): ?array
    {
        $title = is_array($raw) ? $this->line($raw['title'] ?? null, 255) : null;
        $type = is_array($raw) ? ($raw['type'] ?? null) : null;

        return $title === null || Str::slug($title) === '' ? null : [
            'title' => $title,
            'type' => is_string($type) && isset($this->documentTypes()[$type]) ? $type : null,
            'mandatory' => ($raw['mandatory'] ?? true) !== false,
            'notes' => $this->limited($raw['notes'] ?? null, 1500),
        ];
    }

    /** @param  array<string, mixed>  $value */
    private function rowIssue(array $value): ?string
    {
        return match (true) {
            isset($value['min_share_percent'], $value['max_share_percent']) && $value['min_share_percent'] > $value['max_share_percent'] => 'La quota minima supera la massima.',
            isset($value['min_amount'], $value['max_amount']) && $value['min_amount'] > $value['max_amount'] => 'L\'importo minimo supera il massimo.',
            default => null,
        };
    }

    private function limited(mixed $raw, int $max): ?string
    {
        $value = $this->text($raw);

        return $value === null ? null : mb_substr($value, 0, $max);
    }

    /** @param  array<string, mixed>  $value */
    private function limits(array $value): string
    {
        $parts = array_filter([
            $value['min_share_percent'] === null ? null : 'almeno '.$this->number($value['min_share_percent']).'%',
            $value['max_share_percent'] === null ? null : 'al massimo '.$this->number($value['max_share_percent']).'%',
            $value['min_amount'] === null ? null : 'almeno '.$this->euro($value['min_amount']),
            $value['max_amount'] === null ? null : 'al massimo '.$this->euro($value['max_amount']),
        ]);

        return $parts === [] ? ' — nessun limite trovato' : ' — '.implode(', ', $parts);
    }

    /** @param  array<string, mixed>  $value */
    private function intensityText(array $value): string
    {
        return implode(', ', array_filter([
            $value['percentage'] === null ? null : $this->number($value['percentage']).'%',
            $value['max_amount'] === null ? null : 'fino a '.$this->euro($value['max_amount']),
            $value['company_size'] === null ? null : mb_strtolower(CompanySizeClass::options()[$value['company_size']] ?? $value['company_size']),
            $value['chapter'] === null ? null : 'solo «'.$value['chapter'].'»',
            $value['notes'],
        ]));
    }

    private function euro(float|int $value): string
    {
        return number_format((float) $value, 2, ',', '.').' €';
    }

    private function number(float|int $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, ',', ''), '0'), ',');
    }

    private function float(mixed $value): ?float
    {
        return $value === null ? null : round((float) $value, 2);
    }

    private function rawText(mixed $raw): string
    {
        if (is_array($raw) && array_is_list($raw) && $raw === array_filter($raw, is_scalar(...))) {
            return implode(', ', $raw);
        }

        return is_scalar($raw) ? (is_bool($raw) ? ($raw ? 'sì' : 'no') : (string) $raw) : (string) json_encode($raw, JSON_UNESCAPED_UNICODE);
    }
}
