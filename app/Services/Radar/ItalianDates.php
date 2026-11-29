<?php

namespace App\Services\Radar;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Throwable;

/**
 * Date italiane in testo libero, e la scadenza di un avviso.
 *
 * I portali della PA scrivono le date in una dozzina di modi: 15/11/2026,
 * 15 novembre 2026, 2026-11-15, «entro le ore 12:00 del 30 novembre 2026».
 * Qui si riportano tutte a ISO (yyyy-mm-dd).
 *
 * Riportato da radar-bandi (radar/date_it.py), stesse regole.
 */
class ItalianDates
{
    private const MONTHS = [
        'gennaio' => 1, 'febbraio' => 2, 'marzo' => 3, 'aprile' => 4, 'maggio' => 5, 'giugno' => 6,
        'luglio' => 7, 'agosto' => 8, 'settembre' => 9, 'ottobre' => 10, 'novembre' => 11, 'dicembre' => 12,
        'sett' => 9, 'gen' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'mag' => 5, 'giu' => 6,
        'lug' => 7, 'ago' => 8, 'set' => 9, 'ott' => 10, 'nov' => 11, 'dic' => 12,
    ];

    /**
     * Parole che dicono «questa data è una scadenza», non una pubblicazione.
     */
    private const DEADLINE_CUES = '/(*UCP)(scadenz\w*|entro\s+(?:e\s+non\s+oltre\s+)?(?:le\s+ore\s+[\d:\.]+\s+del\s+)?|'
        .'termine\s+(?:ultimo|di\s+presentazione|finale)|'
        .'chiusura\s+(?:dello\s+)?sportello|presentazione\s+delle\s+domande\s+(?:fino\s+al|entro)|'
        .'fino\s+al|non\s+oltre\s+il|al\s+massimo\s+entro)/iu';

    /**
     * Tutte le date del testo, come [posizione in byte, iso], in ordine.
     *
     * @return array<int, array{0: int, 1: string}>
     */
    public static function find(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $found = [];

        if (preg_match_all('/\b(20\d{2})-(\d{1,2})-(\d{1,2})\b/u', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($m as $match) {
                $iso = self::compose((int) $match[3][0], (int) $match[2][0], (int) $match[1][0]);
                if ($iso !== null) {
                    $found[] = [$match[0][1], $iso];
                }
            }
        }

        if (preg_match_all('/\b(\d{1,2})[\/\.\-](\d{1,2})[\/\.\-](20\d{2})\b/u', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($m as $match) {
                $iso = self::compose((int) $match[1][0], (int) $match[2][0], (int) $match[3][0]);
                if ($iso !== null) {
                    $found[] = [$match[0][1], $iso];
                }
            }
        }

        // I nomi lunghi prima dei corti: «set» non deve mangiarsi «settembre».
        $months = implode('|', array_keys(self::MONTHS));

        if (preg_match_all('/\b(\d{1,2})[°º]?\s+('.$months.')\.?\s+(20\d{2})\b/iu', $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($m as $match) {
                $month = self::MONTHS[mb_strtolower($match[2][0])] ?? null;
                if ($month !== null) {
                    $iso = self::compose((int) $match[1][0], $month, (int) $match[3][0]);
                    if ($iso !== null) {
                        $found[] = [$match[0][1], $iso];
                    }
                }
            }
        }

        $unique = [];
        foreach ($found as $pair) {
            $unique[$pair[0].'|'.$pair[1]] = $pair;
        }

        $result = array_values($unique);
        usort($result, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return $result;
    }

    /**
     * Una stringa che dovrebbe essere una data (RFC 822 dei feed, ISO, o
     * italiana), in ISO. Nulla se non si riconosce.
     */
    public static function normalize(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $value = str_replace('GMT', '+0000', $value);

        foreach (['D, d M Y H:i:s O', 'D, d M Y H:i:s T', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:sO', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
            $errors = DateTimeImmutable::getLastErrors();

            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->format('Y-m-d');
            }
        }

        $dates = self::find($value);

        return $dates[0][1] ?? null;
    }

    /**
     * La scadenza: la data futura più vicina dopo una parola-spia.
     *
     * Senza spie si prende la data futura più lontana: nei bandi la scadenza
     * è quasi sempre l'ultima data citata.
     */
    public static function extractDeadline(?string $text, ?CarbonImmutable $today = null): ?string
    {
        $text = (string) $text;

        if ($text === '') {
            return null;
        }

        $todayIso = ($today ?? CarbonImmutable::today())->toDateString();

        $future = array_values(array_filter(
            self::find($text),
            fn (array $pair): bool => $pair[1] >= $todayIso
        ));

        if ($future === []) {
            return null;
        }

        $candidates = [];

        if (preg_match_all(self::DEADLINE_CUES, $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$cue, $offset]) {
                $end = $offset + strlen($cue);

                foreach ($future as [$pos, $iso]) {
                    $distance = $pos - $end;

                    // La data segue la spia, e non troppo lontano.
                    if ($distance >= 0 && $distance <= 120) {
                        $candidates[] = [$distance, $iso];
                    }
                }
            }
        }

        if ($candidates !== []) {
            usort($candidates, fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

            return $candidates[0][1];
        }

        $latest = array_map(fn (array $pair): string => $pair[1], $future);
        rsort($latest);

        return $latest[0];
    }

    private static function compose(int $day, int $month, int $year): ?string
    {
        if (! checkdate($month, $day, $year)) {
            return null;
        }

        try {
            return sprintf('%04d-%02d-%02d', $year, $month, $day);
        } catch (Throwable) {
            return null;
        }
    }
}
