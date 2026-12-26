<?php

namespace App\Services\Grants\Fit;

use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Models\GrantProgram;
use App\Models\GrantProgramField;
use App\Models\GrantProgramValidation;
use App\Models\RadarItem;
use App\Services\Grants\Reading\GrantFieldCatalog;
use App\Services\Grants\Validation\GrantProgramSnapshot;
use App\Services\Radar\RadarPromotionService;

/**
 * I requisiti di un bando che si possono confrontare con un'azienda.
 *
 * Nullo vuol dire «nessuno l'ha letto», elenco vuoto «il bando non mette
 * limiti»: solo il secondo può portare a «Compatibile», e vale solo se una
 * persona l'ha confermato validando. Un valore letto dai PDF che dice altro,
 * finché nessuno decide, lascia il requisito da verificare.
 */
class GrantRequirements
{
    private const NATIONAL = '/\b(nazionale|tutta italia|intero territorio|tutto il territorio|italia)\b/iu';

    /** Da quale campo letto dipende ogni requisito. */
    private const FIELDS = [
        'territory' => 'territory',
        'territory_level' => 'territory',
        'ateco_included' => 'ateco',
        'ateco_excluded' => 'ateco',
        'eligible_company_sizes' => 'size',
        'aid_scheme' => 'scheme',
        'ownership_requirements' => 'ownership',
    ];

    /** Dentro una regione, solo una parte: la sede giusta va guardata sull'Avviso. */
    private const PARTIAL_AREA = '/\b(zes|zfu|aree?|zon[ae]|comun[ei]|distrett\w*|cratere|esclus\w*|tranne|eccett\w*)\b/iu';

    /**
     * @param  array<int, string>|null  $sizes
     * @param  array<int, string>|null  $atecoIncluded
     * @param  array<int, string>  $atecoExcluded
     * @param  array<int, string>  $needs
     * @param  array<int, string>|null  $ownership  imprese giovanili o femminili: requisito o premio
     * @param  string  $who  titolo e beneficiari
     * @param  array<int, string>  $unconfirmed  requisiti con un valore letto dal PDF che aspetta una decisione
     */
    public function __construct(
        public readonly ?array $sizes,
        public readonly ?array $atecoIncluded,
        public readonly array $atecoExcluded,
        public readonly ?string $territory,
        public readonly ?string $territoryLevel,
        public readonly ?AidScheme $scheme,
        public readonly string $deMinimisSector = 'general',
        public readonly ?float $minAid = null,
        public readonly array $needs = [],
        public readonly array $unconfirmed = [],
        public readonly string $about = '',
        public readonly ?array $ownership = null,
        public readonly string $who = '',
    ) {}

    public static function fromProgram(GrantProgram $program): self
    {
        // Validato non basta: prima il riepilogo non mostrava i campi vuoti, e
        // le validazioni più vecchie non dicono che cosa si era controllato.
        $seen = $program->validation_state?->isValidated() === true
            ? $program->validations()->where('event', GrantProgramValidation::VALIDATED)->first()->snapshot ?? []
            : [];
        $list = fn (?array $values, string $key): ?array => match (true) {
            ($values ?? []) !== [] => array_map(strval(...), $values),
            ($seen[$key]['value'] ?? null) === GrantProgramSnapshot::NO_LIMIT => [],
            default => null,
        };

        // Un elenco di sole lettere («C») non si confronta con un codice numerico.
        $included = $list($program->ateco_included, 'ateco_included');
        $readable = $included === null ? null : array_values(array_filter($included, fn (string $code): bool => CompanyTraits::digits($code) !== ''));

        return new self(
            sizes: $list($program->eligible_company_sizes, 'company_sizes'),
            atecoIncluded: $included !== [] && $readable === [] ? null : $readable,
            atecoExcluded: array_map(strval(...), $program->ateco_excluded ?? []),
            territory: filled($program->territory) ? $program->territory : null,
            territoryLevel: $program->territory_level,
            // «Non applicabile» è anche il valore di partenza.
            scheme: $program->aid_scheme === AidScheme::NotApplicable && ($seen['aid_scheme']['value'] ?? null) !== AidScheme::NotApplicable->label() ? null : $program->aid_scheme,
            deMinimisSector: $program->de_minimis_sector ?: 'general',
            minAid: $program->min_aid_amount,
            needs: array_map(strval(...), $program->need_categories ?? []),
            unconfirmed: self::unconfirmed($program),
            about: self::aboutProgram($program),
            ownership: $program->ownership_requirements ?: null,
            who: self::whoProgram($program),
        );
    }

    public static function whoProgram(GrantProgram $program): string
    {
        return implode('. ', array_filter([$program->name, $program->measure, $program->beneficiaries]));
    }

    /** Di che cosa parla il bando, per confrontarlo con l'attività dell'azienda. */
    public static function aboutProgram(GrantProgram $program): string
    {
        return implode(' ', array_filter([$program->name, $program->measure, $program->description, $program->beneficiaries]));
    }

    /**
     * I campi vuoti di un bando già validato che nessuno ha ancora detto se
     * vogliano dire «nessun limite». Quelli con un valore letto dal PDF si
     * decidono là, non qui.
     *
     * @return array<int, string>
     */
    public static function emptyToConfirm(GrantProgram $program): array
    {
        if ($program->validation_state?->isValidated() !== true) {
            return [];
        }

        $grant = self::fromProgram($program);

        return array_values(array_filter([
            $grant->atecoIncluded === null && blank($program->ateco_included) && ! in_array('ateco', $grant->unconfirmed, true) ? 'settori (ATECO)' : null,
            $grant->sizes === null && ! in_array('size', $grant->unconfirmed, true) ? 'dimensioni d\'impresa' : null,
            $grant->scheme === null && ! in_array('scheme', $grant->unconfirmed, true) ? 'regime di aiuto' : null,
        ]));
    }

    /** Ci sono requisiti scritti a parole, che il confronto non sa leggere? */
    public static function hasOther(GrantProgram $program): bool
    {
        return filled($program->beneficiaries)
            || $program->readFields()->where('field', 'beneficiaries')->where('status', GrantProgramField::PROPOSED)->exists();
    }

    /**
     * I requisiti per cui il PDF dice qualcosa di diverso dal bando e nessuno
     * ha ancora deciso. Se la lettura dà lo stesso valore non c'è dubbio.
     *
     * @return array<int, string>
     */
    private static function unconfirmed(GrantProgram $program): array
    {
        $catalog = app(GrantFieldCatalog::class);
        $found = [];

        foreach ($program->readFields()->whereIn('field', array_keys(self::FIELDS))->get() as $field) {
            $waiting = $field->isDecided() ? $field->new_candidates : $field->candidates;
            $current = $catalog->canonical($field->field, $catalog->current($program, $field->field));

            // Dimensioni e ATECO arrivano anche a pezzi: conta l'insieme.
            if ($waiting !== null && $waiting !== [] && $catalog->isSet($field->field)) {
                $waiting = [['value' => $catalog->union($field->field, $waiting)]];
            }

            foreach ($waiting ?? [] as $candidate) {
                // Una premialità da confermare non decide chi può partecipare.
                if ($field->field === 'ownership_requirements' && array_intersect((array) ($candidate['value'] ?? []), [OwnershipMatch::YOUTH, OwnershipMatch::WOMEN]) === []) {
                    continue;
                }

                if ($catalog->canonical($field->field, $candidate['value'] ?? null) !== $current) {
                    $found[] = self::FIELDS[$field->field];
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Dalla scheda letta sulla pagina dell'avviso: un'anteprima, prima di
     * metterlo a catalogo. Quello che non si riconosce resta «non letto».
     */
    public static function fromRadar(RadarItem $item): ?self
    {
        $sheet = $item->sheet;

        if (! is_array($sheet) || isset($sheet['errore'])) {
            return null;
        }

        $text = fn (string $key): ?string => is_scalar($sheet[$key] ?? null) && trim((string) $sheet[$key]) !== '' && strtolower(trim((string) $sheet[$key])) !== 'null'
            ? trim((string) $sheet[$key])
            : null;

        $scheme = (string) $text('regime_aiuto');
        $needs = [];

        foreach ((array) $item->themes as $theme) {
            foreach (RadarPromotionService::THEME_TO_NEEDS[$theme] ?? [] as $need) {
                $needs[] = $need->value;
            }
        }

        $requirements = new self(
            sizes: self::sizesIn($text('dimensione_impresa')),
            atecoIncluded: self::atecoIn($text('settori_ammessi')),
            atecoExcluded: [],
            territory: $text('territorio'),
            territoryLevel: null,
            scheme: match (true) {
                (bool) preg_match('/de\s*minimis/i', $scheme) => preg_match('/esenzione|gber|651/i', $scheme) ? null : AidScheme::DeMinimis,
                (bool) preg_match('/esenzione|gber|651/i', $scheme) => AidScheme::Exemption,
                default => null,
            },
            needs: array_values(array_unique($needs)),
            about: implode(' ', array_filter([$item->title, $text('oggetto'), $text('beneficiari'), $text('settori_ammessi')])),
            who: $item->title.'. '.$text('beneficiari'),
        );

        return $requirements->isEmpty() ? null : $requirements;
    }

    /** Niente da confrontare: un numero qui sarebbe inventato. */
    public function isEmpty(): bool
    {
        return $this->sizes === null && $this->atecoIncluded === null && $this->atecoExcluded === []
            && $this->territory === null && $this->territoryLevel === null && $this->scheme === null;
    }

    public function isNational(): bool
    {
        return $this->territoryLevel === 'nazionale'
            || ($this->territoryLevel === null && $this->territory !== null
                && preg_match(self::NATIONAL, $this->territory) === 1 && preg_match(self::PARTIAL_AREA, $this->territory) !== 1);
    }

    /** La regione giusta non basta: il bando vale solo in una sua parte. */
    public function isPartialArea(): bool
    {
        return in_array($this->territoryLevel, ['provinciale', 'comunale'], true)
            || preg_match(self::PARTIAL_AREA, (string) $this->territory) === 1;
    }

    /** @return array<int, string>|null */
    private static function sizesIn(?string $text): ?array
    {
        if ($text === null || preg_match('/esclus|tranne|eccett|non ammess/iu', $text)) {
            return null;
        }

        $found = [];

        foreach ([
            '/\bmicro/iu' => [CompanySizeClass::Micro],
            '/\bpiccol/iu' => [CompanySizeClass::Piccola],
            '/\bmedi[ea]/iu' => [CompanySizeClass::Media],
            '/\bgrand[ie]/iu' => [CompanySizeClass::Grande],
            '/\b(m?pmi)\b/iu' => [CompanySizeClass::Micro, CompanySizeClass::Piccola, CompanySizeClass::Media],
        ] as $pattern => $sizes) {
            if (preg_match($pattern, $text)) {
                foreach ($sizes as $size) {
                    $found[$size->value] = true;
                }
            }
        }

        if ($found !== []) {
            // «Piccole e medie imprese» comprende le micro.
            return array_keys(isset($found['piccola'], $found['media']) ? ['micro' => true] + $found : $found);
        }

        return preg_match('/\b(tutte|qualsiasi|ogni)\b/iu', $text) ? [] : null;
    }

    /** @return array<int, string>|null */
    private static function atecoIn(?string $text): ?array
    {
        if ($text === null || preg_match('/esclus|tranne|eccett|non ammess|salvo/iu', $text)) {
            return null;
        }

        if (preg_match('/\bateco\b/iu', $text) && preg_match_all('/\b\d{2}(?:\.\d{1,2}){0,2}\b/', $text, $codes)) {
            return array_values(array_unique($codes[0]));
        }

        return preg_match('/\b(tutti i settori|qualsiasi settore|ogni settore)\b/iu', $text) ? [] : null;
    }
}
