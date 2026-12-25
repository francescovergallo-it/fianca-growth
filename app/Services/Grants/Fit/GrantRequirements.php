<?php

namespace App\Services\Grants\Fit;

use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Models\GrantProgram;
use App\Models\RadarItem;
use App\Services\Radar\RadarPromotionService;

/**
 * I requisiti di un bando che si possono confrontare con un'azienda.
 *
 * Nullo vuol dire «nessuno l'ha letto», elenco vuoto «il bando non mette
 * limiti»: solo il secondo può portare a «Compatibile».
 */
class GrantRequirements
{
    private const NATIONAL = '/\b(nazionale|tutta italia|intero territorio|tutto il territorio|italia)\b/iu';

    /** Dentro una regione, solo una parte: la sede giusta va guardata sull'Avviso. */
    private const PARTIAL_AREA = '/\b(zes|zfu|aree?|zon[ae]|comun[ei]|distrett\w*|cratere|esclus\w*|tranne|eccett\w*)\b/iu';

    /**
     * @param  array<int, string>|null  $sizes
     * @param  array<int, string>|null  $atecoIncluded
     * @param  array<int, string>  $atecoExcluded
     * @param  array<int, string>  $needs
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
    ) {}

    public static function fromProgram(GrantProgram $program): self
    {
        // Un campo vuoto su un bando validato è una risposta, altrimenti una lacuna.
        $validated = $program->validation_state?->isValidated() ?? false;
        $list = fn (?array $values): ?array => ($values ?? []) !== [] ? array_map(strval(...), $values) : ($validated ? [] : null);

        // Un elenco di sole lettere («C») non si confronta con un codice numerico.
        $included = $list($program->ateco_included);
        $readable = $included === null ? null : array_values(array_filter($included, fn (string $code): bool => CompanyTraits::digits($code) !== ''));

        return new self(
            sizes: $list($program->eligible_company_sizes),
            atecoIncluded: $included !== [] && $readable === [] ? null : $readable,
            atecoExcluded: array_map(strval(...), $program->ateco_excluded ?? []),
            territory: filled($program->territory) ? $program->territory : null,
            territoryLevel: $program->territory_level,
            // «Non applicabile» è anche il valore di partenza.
            scheme: $program->aid_scheme === AidScheme::NotApplicable && ! $validated ? null : $program->aid_scheme,
            deMinimisSector: $program->de_minimis_sector ?: 'general',
            minAid: $program->min_aid_amount,
            needs: array_map(strval(...), $program->need_categories ?? []),
        );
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
