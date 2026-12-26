<?php

namespace App\Services\Grants;

use App\Models\GrantProgram;
use App\Models\RadarItem;
use App\Services\Grants\Fit\CompanyTraits;
use Illuminate\Support\Collection;

/**
 * Dove vale una misura: Europa, Italia, una o più regioni, un territorio più
 * piccolo. Si ricava da quello che c'è già, senza AI: il livello scritto, il
 * territorio, il titolo, l'ente e la fonte. Se non basta, non si indovina.
 */
class GrantArea
{
    public const UNKNOWN = 'da_indicare';

    public const SCOPES = [
        'europeo' => 'Europei',
        'nazionale' => 'Nazionali',
        'regionale' => 'Regionali',
        'locale' => 'Locali',
        self::UNKNOWN => 'Da indicare',
    ];

    /** Al singolare, accanto a una misura sola. */
    private const ONE = ['europeo' => 'Europeo', 'nazionale' => 'Nazionale', 'regionale' => 'Regionale', 'locale' => 'Locale', self::UNKNOWN => 'Ambito da indicare'];

    /** I livelli delle fonti e dei bandi più piccoli di una regione. */
    private const LOCAL = ['provinciale', 'comunale', 'camerale', 'gal'];

    /** Programmi che apre direttamente l'Unione: FESR, FSE e JTF li gestiscono Stato e regioni. */
    private const EUROPEAN = '/\b(horizon( europe)?|europa digitale|digital europe|programma life|life programme|erasmus|europa creativa|creative europe|interreg|eurostars|eureka|single market programme|eic accelerator|innovation fund|connecting europe|commissione europea|european commission|eismea|cinea|eacea)\b/';

    private const NATIONAL = '/\b(tutta italia|tutto il territorio (nazionale|italiano)|intero territorio nazionale|territorio nazionale|nazionale|italia|mezzogiorno|zes unica|regioni del sud)\b/';

    private const NATIONAL_BODY = '/\b(mimit|mise|masaf|mase|invitalia|simest|inail|isi inail|ismea|gse|agenzia delle entrate|ministero|unioncamere nazionale|nuova sabatini|transizione (4|5) 0|smart start|resto al sud|autoimpiego|credito d imposta|conto termico|fondo di garanzia)\b/';

    private const LOCAL_BODY = '/\b(comune di|provincia di|gal|camera di commercio|cciaa|asi)\b/';

    /** Nomi delle province e dei territori, senza quelli che sono anche parole comuni. */
    private const PLACES = [
        'Abruzzo' => 'l aquila|chieti|pescara|teramo',
        'Basilicata' => 'matera|provincia di potenza|lucania',
        'Calabria' => 'cosenza|catanzaro|crotone|reggio calabria|vibo valentia',
        'Campania' => 'avellino|benevento|caserta|napoli|salerno',
        'Emilia-Romagna' => 'bologna|forli|cesena|ferrara|modena|piacenza|parma|ravenna|reggio emilia|rimini|emilia|romagna',
        'Friuli-Venezia Giulia' => 'gorizia|pordenone|trieste|udine|friuli',
        'Lazio' => 'frosinone|latina|rieti|roma|viterbo',
        'Liguria' => 'genova|la spezia|savona',
        'Lombardia' => 'bergamo|brescia|cremona|mantova|milano|monza|pavia|sondrio|varese',
        'Marche' => 'ancona|ascoli piceno|fermo|macerata|pesaro|urbino|regione marche',
        'Molise' => 'campobasso|isernia',
        'Piemonte' => 'torino|asti|biella|cuneo|novara|vercelli|verbania',
        'Puglia' => 'bari|barletta|brindisi|foggia|lecce|taranto|salento|valle d itria|gargano|pugliese|pugliesi',
        'Sardegna' => 'cagliari|nuoro|oristano|sassari|sulcis',
        'Sicilia' => 'agrigento|caltanissetta|catania|enna|messina|palermo|ragusa|siracusa|trapani|siciliana',
        'Toscana' => 'arezzo|firenze|grosseto|livorno|lucca|pisa|pistoia|siena',
        'Trentino-Alto Adige' => 'bolzano|trento|trentino|alto adige',
        'Umbria' => 'perugia|terni',
        "Valle d'Aosta" => 'aosta',
        'Veneto' => 'belluno|padova|rovigo|treviso|venezia|verona|vicenza',
    ];

    /** Oltre queste, un elenco di regioni è una misura nazionale. */
    private const MAX_REGIONS = 8;

    /** @return array{scope: string, regions: array<int, string>} */
    public function ofRadarItem(RadarItem $item): array
    {
        $source = (array) config('radar.sources.'.$item->source_key, []);
        $sheet = is_array($item->sheet) && ! isset($item->sheet['errore']) ? $item->sheet : [];
        $text = fn (string $key): ?string => is_string($sheet[$key] ?? null) ? $sheet[$key] : null;

        return $this->classify($item->level, $text('territorio'), $item->title, $text('ente_erogatore'), $source['region'] ?? null);
    }

    /** @return array{scope: string, regions: array<int, string>} */
    public function ofProgram(GrantProgram $program): array
    {
        $title = $program->name.' '.$program->measure;

        if ($program->territory_level === null) {
            return $this->classify(null, $program->territory, $title, $program->funding_entity, null);
        }

        $scope = in_array($program->territory_level, self::LOCAL, true) ? 'locale' : $program->territory_level;

        return ['scope' => $scope, 'regions' => in_array($scope, ['regionale', 'locale'], true)
            ? ($this->regionsIn($program->territory) ?: $this->regionsIn($title.' '.$program->funding_entity)) : []];
    }

    /** @param  array{scope: string, regions: array<int, string>}  $area */
    public function label(array $area): string
    {
        return implode(' · ', array_filter([self::ONE[$area['scope']], implode(', ', $area['regions'])]));
    }

    /**
     * Quante misure per ambito e per regione, e quali restano con la scelta
     * fatta. Ogni numero tiene conto dell'altro filtro.
     *
     * @param  Collection<int, array{scope: string, regions: array<int, string>}>  $areas  per id
     * @return array{ids: array<int, int>, scopes: array<string, int>, regions: array<string, int>}
     */
    public function filter(Collection $areas, string $scope, string $region): array
    {
        $inScope = fn (array $area): bool => $scope === '' || $area['scope'] === $scope;
        $inRegion = fn (array $area): bool => $region === '' || in_array($region, $area['regions'], true);
        $regions = $areas->filter($inScope)->pluck('regions')->flatten()->countBy()->sortKeys()->all();

        return [
            'ids' => $areas->filter(fn (array $area): bool => $inScope($area) && $inRegion($area))->keys()->all(),
            'scopes' => $areas->filter($inRegion)->countBy('scope')->all(),
            // La regione scelta resta nell'elenco anche quando non ha più misure.
            'regions' => $region === '' ? $regions : $regions + [$region => 0],
        ];
    }

    /** @return array<int, string> */
    public static function regions(): array
    {
        return array_keys(self::PLACES);
    }

    /** @return array{scope: string, regions: array<int, string>} */
    private function classify(?string $level, ?string $territory, string $title, ?string $body, ?string $sourceRegion): array
    {
        [$where, $what, $who] = array_map(fn (?string $text): string => CompanyTraits::words($text), [$territory, $title, $body]);
        $small = in_array($level, self::LOCAL, true) || ($level === null && preg_match(self::LOCAL_BODY, $who.$what) === 1);
        $place = fn (array $regions): array => count($regions) > self::MAX_REGIONS
            ? ['scope' => 'nazionale', 'regions' => []]
            : ['scope' => $small ? 'locale' : 'regionale', 'regions' => $regions];
        $wide = fn (string $scope): array => ['scope' => $scope, 'regions' => []];

        return match (true) {
            preg_match(self::EUROPEAN, $what) === 1 => $wide('europeo'),
            preg_match('/\b(commissione europea|european commission|eismea|cinea|eacea)\b/', $who) === 1 => $wide('europeo'),
            // «Territorio nazionale; riserva per le regioni…»: la riserva non restringe.
            $this->isNationwide($where) => $wide('nazionale'),
            // Il territorio dichiarato vale più del titolo.
            ($named = $this->regionsIn($territory)) !== [] => $place($named),
            preg_match('/\b(unione europea|paesi ue|stati membri|tutta europa)\b/', $where) === 1 => $wide('europeo'),
            preg_match(self::NATIONAL, $where) === 1 => $wide('nazionale'),
            ($named = $this->regionsIn($title)) !== [] => $place($named),
            // Camere di commercio e comuni rilanciano anche misure dello Stato.
            preg_match(self::NATIONAL_BODY, $what.$who) === 1 => $wide('nazionale'),
            ($named = $this->regionsIn($body)) !== [] => $place($named),
            $level === 'europeo', $level === 'nazionale' => $wide($level),
            $sourceRegion !== null => $place([$sourceRegion]),
            $level !== null => $place([]),
            default => $wide(self::UNKNOWN),
        };
    }

    private function isNationwide(string $where): bool
    {
        $declared = (preg_split('/\briserv/', $where) ?: [$where])[0];

        return preg_match('/\b(?<!resto del )(territorio (nazionale|italiano)|tutta italia)\b/', $where) === 1
            || (preg_match(self::NATIONAL, $declared) === 1 && $this->regionsIn($declared) === []);
    }

    /** @return array<int, string> */
    private function regionsIn(?string $text): array
    {
        $text = CompanyTraits::words($text);

        // «Marche» è anche una parola comune: vale solo dopo «regione» o da sola.
        return array_values(array_filter(self::regions(), fn (string $region): bool => ($region === 'Marche' ? $text === ' marche ' : str_contains($text, CompanyTraits::words($region)))
            || preg_match('/ ('.self::PLACES[$region].') /', $text) === 1));
    }
}
