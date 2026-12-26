<?php

namespace App\Services\Grants\Fit;

use App\Models\Client;

/**
 * Le parole che l'attività dell'azienda e il testo di un bando hanno in
 * comune: «fotovoltaico», «turismo». È un indizio per scegliere, mai un
 * requisito: non rende compatibile né esclude nessuno.
 */
class ActivityMatch
{
    /** Parole che stanno in ogni visura e in ogni bando. */
    private const COMMON = '/^(impres|aziend|attivi|serviz|lavor|produ|realiz|settor|gestio|proget|invest|svilup|interv|contri|agevol|sosteg|materi|genera|client|privat|pubbli|ambito|compre|relati|fornit|vendit|tecnic|acquis|territ|region|provin|comun|puglia|italia|nazion|societ|svolg|occup|princi|second|divers|vari|sistem|strutt|impian|macchi|attrez|consul|formaz|commer|ammini|finanz|econom|operat|oggett|propri|esclus|inclus|qualsi|persona|specia|esecuz|costit|benefi|ammiss|spesa|spese|piccol|medie|grandi|creazi|suppor|soluzi|nuov|bando|avviso|misura|assist|soggett|person|manute|install|proces|competi|crescit|period|presen|opport)/';

    /** @return array<int, string> al massimo cinque, come le scrive l'azienda */
    public function shared(Client $client, string $text): array
    {
        $grant = [];

        foreach ($this->words($text) as $word) {
            $grant[mb_substr($word, 0, 7)] = true;
        }

        $shared = [];

        foreach ($this->words($client->activity_summary.' '.$client->ateco_description) as $word) {
            $stem = mb_substr($word, 0, 7);

            if (isset($grant[$stem])) {
                $shared[$stem] ??= $word;
            }
        }

        return array_slice(array_values($shared), 0, 5);
    }

    /** @return array<int, string> */
    private function words(string $text): array
    {
        return array_values(array_filter(
            explode(' ', trim(CompanyTraits::words($text))),
            fn (string $word): bool => strlen($word) >= 6 && preg_match(self::COMMON, $word) !== 1
        ));
    }
}
