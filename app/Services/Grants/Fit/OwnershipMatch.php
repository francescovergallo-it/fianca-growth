<?php

namespace App\Services\Grants\Fit;

use App\Enums\FitOutcome;
use App\Models\Client;
use App\Models\ClientParticipation;
use App\Models\ClientPerson;
use App\Support\FiscalCode;
use Closure;
use Illuminate\Support\Collection;

/**
 * L'azienda è giovanile o femminile? Lo dicono i soci e gli amministratori in
 * scheda, con il codice fiscale: mai il nome.
 *
 * Ogni bando ha la sua soglia. «Sì» vuol dire che passa quella più alta fra le
 * usuali (due terzi di quote e amministratori; il 60% dei soci per società di
 * persone e cooperative), «no» che non arriva nemmeno a metà. In mezzo si legge
 * l'Avviso.
 */
class OwnershipMatch
{
    public const YOUTH = 'giovanile';

    public const WOMEN = 'femminile';

    private const NAMES = [self::YOUTH => 'giovanile', self::WOMEN => 'femminile'];

    private const WHO = [self::YOUTH => 'giovani', self::WOMEN => 'donne'];

    /** Nei beneficiari o nel titolo: abbastanza per chiedere di guardare. */
    private const MENTIONS = [
        self::YOUTH => '/(*UCP)\b(giovani|giovanil\w*|under\s*(3\d|4[01]))\b/iu',
        self::WOMEN => '/(*UCP)\b(donn[ae]|femminil\w*|imprenditric\w*)\b/iu',
    ];

    /** Nella stessa frase: un vantaggio, non una porta. */
    private const REWARD = '/(*UCP)\b(punteggi\w*|punti|premial\w*|premi|maggiorazion\w*|maggiorat\w*|priorit\w*|preferenz\w*|riserv[ae])\b/iu';

    private const RESTRICTION = '/(*UCP)\b(sol[oi]|soltanto|esclusivament\w*|unicament\w*|riservat\w*)\b/iu';

    private const BY_HEAD = '/\b(s\.?\s?n\.?\s?c|s\.?\s?a\.?\s?s|cooperativ\w*|consort\w*|societ\S+ semplice|nome collettivo|accomandita semplice)\b/iu';

    private const INDIVIDUAL = '/\b(individuale|ditta)\b/iu';

    private const DEFAULT_AGE = 35;

    /** @return array<int, string> i requisiti che il testo nomina */
    public static function mentioned(string $text): array
    {
        return array_keys(array_filter(self::MENTIONS, fn (string $pattern): bool => preg_match($pattern, $text) === 1));
    }

    /** @return array<int, string> quelli nominati soltanto dove si parla di un premio */
    private static function onlyRewarded(string $text): array
    {
        $clauses = preg_split('/[.;\n]+/u', $text) ?: [];

        return array_values(array_filter(self::mentioned($text), function (string $kind) use ($clauses): bool {
            foreach ($clauses as $clause) {
                if (preg_match(self::MENTIONS[$kind], $clause) === 1
                    && (preg_match(self::REWARD, $clause) !== 1 || preg_match(self::RESTRICTION, $clause) === 1)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /**
     * @param  array<int, string>|null  $declared  quello che è scritto sul bando
     * @param  string  $about  il testo del bando, per il limite di età
     * @param  string  $who  titolo e beneficiari
     * @return array{0: FitOutcome, 1: string}|null null se il bando non lo chiede
     */
    public function required(Client $client, ?array $declared, string $about, string $who): ?array
    {
        $wanted = array_values(array_intersect(array_keys(self::NAMES), $declared ?? []));

        if ($wanted === []) {
            $mentioned = ($declared ?? []) === [] ? array_diff(self::mentioned($who), self::onlyRewarded($who)) : [];

            return $mentioned === [] ? null : [FitOutcome::ToVerify, sprintf(
                'Il bando nomina %s, ma sulla sua scheda non è detto se è un requisito.', implode(' e ', array_map(fn (string $kind): string => self::WHO[$kind], $mentioned))
            )];
        }

        $results = array_map(fn (string $kind): array => $this->of($client, $kind, $about), $wanted);

        foreach ([FitOutcome::Compatible, FitOutcome::ToVerify] as $outcome) {
            foreach ($results as $result) {
                if ($result[0] === $outcome) {
                    return $result;
                }
            }
        }

        return [FitOutcome::Incompatible, implode(' ', array_column($results, 1))];
    }

    /**
     * @param  array<int, string>|null  $declared
     * @return array<int, array{text: string, met: bool}> le premialità, per chi valuta
     */
    public function rewarded(Client $client, ?array $declared, string $about, string $who): array
    {
        $rows = [];
        $guessed = ($declared ?? []) === [];
        $declared = $guessed ? array_map(fn (string $kind): string => $kind.'_premiale', self::onlyRewarded($who)) : $declared;

        foreach (array_keys(self::NAMES) as $kind) {
            if (in_array($kind.'_premiale', $declared, true)) {
                [$outcome, $text] = $this->of($client, $kind, $about);
                $rows[] = ['text' => ($guessed ? 'Il bando sembra premiare le imprese ' : 'Il bando premia le imprese ').($kind === self::YOUTH ? 'giovanili' : 'femminili').'. '.$text, 'met' => $outcome === FitOutcome::Compatible];
            }
        }

        return $rows;
    }

    /** @return array{0: FitOutcome, 1: string} */
    public function of(Client $client, string $kind, string $about = ''): array
    {
        $name = self::NAMES[$kind];
        $ages = $this->ageLimits($about);
        $belongs = fn (ClientPerson $person): ?bool => $kind === self::WOMEN ? $this->isWoman($person) : $this->isYoung($person, $ages);
        $admins = $client->people->filter(fn (ClientPerson $p): bool => $p->is_administrator || $p->is_legal_representative);

        if (preg_match(self::INDIVIDUAL, (string) $client->legal_form) === 1) {
            $owner = $admins->first() ?? $client->people->first();

            return match ($owner === null ? null : $belongs($owner)) {
                true => [FitOutcome::Compatible, "Impresa {$name}: lo è chi ne è titolare."],
                false => [FitOutcome::Incompatible, "Non risulta impresa {$name}, guardando chi ne è titolare."],
                null => [FitOutcome::ToVerify, "Impresa {$name} da verificare: manca il titolare o il suo codice fiscale."],
            };
        }

        $owners = $client->people->where('is_shareholder', true);
        $companies = $client->participations->where('direction', ClientParticipation::DIRECTION_IN);

        if ($owners->isEmpty() && $companies->isEmpty()) {
            return [FitOutcome::ToVerify, "Impresa {$name} da verificare: mancano i soci nella scheda dell'azienda."];
        }

        $byHead = preg_match(self::BY_HEAD, (string) $client->legal_form) === 1;
        $each = 100 / ($owners->count() + $companies->count());
        [$yes, $no] = [0.0, 0.0];

        foreach ($owners as $person) {
            $part = $byHead ? $each : (float) $person->ownership_percent;
            $answer = $belongs($person);
            $yes += $answer === true ? $part : 0.0;
            $no += $answer === false ? $part : 0.0;
        }

        // Le quote delle società socie, quelle mancanti e chi non ha codice fiscale.
        $unknown = max(0.0, 100 - $yes - $no);
        $share = sprintf('%s%% %s a %s', rtrim(rtrim(number_format($yes, 1, ',', ''), '0'), ','), $byHead ? 'dei soci sono' : 'delle quote', self::WHO[$kind]);
        $share = $byHead ? str_replace(' a '.self::WHO[$kind], ' '.self::WHO[$kind], $share) : $share;

        if ($yes + $unknown < 49.99) {
            return [FitOutcome::Incompatible, "Non risulta impresa {$name}: {$share}."];
        }

        $directors = $admins->filter(fn (ClientPerson $p): bool => $p->is_administrator);
        $directors = $directors->isEmpty() ? $admins : $directors;
        $led = $directors->filter(fn (ClientPerson $p): bool => $belongs($p) === true)->count();
        $board = $directors->isEmpty() ? 'amministratori non indicati' : "{$led} su {$directors->count()} fra gli amministratori";

        // I soci di persone e cooperative si contano a teste e bastano loro.
        $met = $byHead ? $yes >= 59.99 : $yes >= 66.6 && $directors->isNotEmpty() && $led * 3 >= $directors->count() * 2;
        $facts = $byHead ? $share : "{$share}, {$board}";

        if ($met) {
            return [FitOutcome::Compatible, "Impresa {$name}: {$facts}."];
        }

        // Con dati che mancano una percentuale direbbe il falso: si dice che cosa manca.
        $missing = $this->missing($owners->merge($directors), $belongs, $byHead, $companies->pluck('participated_name')->all(), $kind);

        return [FitOutcome::ToVerify, "Impresa {$name} da verificare: ".($missing === []
            ? "{$facts}. Controlla la soglia dell'Avviso."
            : implode('; ', $missing).'.'.($yes > 0 ? " Per ora risulta: {$facts}." : ''))];
    }

    /**
     * @param  Collection<int, ClientPerson>  $people
     * @param  Closure(ClientPerson): ?bool  $belongs
     * @param  array<int, string>  $companies
     * @return array<int, string>
     */
    private function missing(Collection $people, Closure $belongs, bool $byHead, array $companies, string $kind): array
    {
        $names = fn (Collection $rows): string => $rows->pluck('full_name')->unique()->implode(', ');
        $unread = $people->filter(fn (ClientPerson $p): bool => $belongs($p) === null);
        $noCode = $unread->filter(fn (ClientPerson $p): bool => FiscalCode::parse($p->fiscal_code) === null && ($kind === self::WOMEN || $p->birth_date === null));
        $atLimit = $unread->diff($noCode);
        $noShare = $byHead ? collect() : $people->filter(fn (ClientPerson $p): bool => $p->is_shareholder && $p->ownership_percent === null);

        return array_values(array_filter([
            $noCode->isEmpty() ? null : 'manca un codice fiscale valido per '.$names($noCode),
            $atLimit->isEmpty() ? null : 'età vicina al limite per '.$names($atLimit),
            $noShare->isEmpty() ? null : 'manca la quota di '.$names($noShare),
            $companies === [] ? null : 'fra i soci ci sono società ('.implode(', ', $companies).')',
        ]));
    }

    /** @return array<int, string> per la scheda dell'azienda */
    public function describe(Client $client): array
    {
        return array_map(fn (string $kind): string => $this->of($client, $kind)[1], [self::WOMEN, self::YOUTH]);
    }

    private function isWoman(ClientPerson $person): ?bool
    {
        return FiscalCode::parse($person->fiscal_code)?->isFemale();
    }

    /** @param  array<int, int>  $limits */
    private function isYoung(ClientPerson $person, array $limits): ?bool
    {
        $age = ($person->birth_date ?? FiscalCode::parse($person->fiscal_code)?->birthDate())?->age;

        return match (true) {
            $age === null => null,
            $age < min($limits) => $age >= 18,
            $age > max($limits) => false,
            // Al limite conta come lo scrive l'Avviso: «35 anni compiuti» o «non compiuti».
            default => null,
        };
    }

    /** @return array<int, int> 35, e le altre età scritte nel bando */
    private function ageLimits(string $about): array
    {
        preg_match_all('/(*UCP)\bunder\s*(\d{2})\b|\b(\d{2})\s*(?:°\s*)?ann[io]\b/iu', $about, $found, PREG_SET_ORDER);
        $ages = array_map(fn (array $match): int => (int) end($match), $found);

        // «Non aver compiuto 36 anni» vuol dire averne al massimo 35.
        return [self::DEFAULT_AGE, ...array_map(fn (int $age): int => in_array($age, [36, 41], true) ? $age - 1 : $age, array_filter($ages, fn (int $age): bool => $age >= 28 && $age <= 41))];
    }
}
