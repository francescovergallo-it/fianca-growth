<?php

namespace App\Enums;

/**
 * Quanto strettamente il bando lega la spesa a quello che era previsto.
 *
 * Decide una cosa sola, ma pesante: se un acquisto diverso dal previsto e' una
 * variazione da CHIEDERE o un fatto normale.
 *
 * Sbagliarla nel verso permissivo fa perdere la spesa in rendicontazione -
 * l'ente trova un bene che non e' quello autorizzato e la esclude. Per questo
 * il default e' il piu' restrittivo: se il dato non e' stato inserito, la
 * piattaforma chiede una variazione che forse non serviva, invece di tacere su
 * una che serviva.
 */
enum SpendingConstraint: string
{
    /**
     * La spesa e' legata al BENE dettagliato nel preventivo presentato.
     *
     * Citati nella riunione: Nidi, TecnoNidi, Resto al Sud. Qualsiasi cambio
     * di bene richiede una richiesta formale.
     */
    case DettaglioPreventivo = 'vincolo_dettaglio_preventivo';

    /**
     * Dentro la stessa CATEGORIA si puo' variare.
     *
     * Citato nella riunione: MiniPIA, dove parte delle scaffalature si puo'
     * destinare ad altre attrezzature della stessa categoria.
     */
    case Categoria = 'vincolo_categoria';

    /**
     * Le due condizioni insieme: si puo' variare dentro la categoria, ma la
     * spesa resta legata al preventivo. Il cambio e' ammesso e va chiesto.
     */
    case CategoriaEPreventivo = 'vincolo_categoria_preventivo';

    /** Regole proprie, descritte a parole. */
    case Altro = 'altro';

    public function label(): string
    {
        return match ($this) {
            self::DettaglioPreventivo => 'Vincolato al bene del preventivo',
            self::Categoria => 'Variazioni ammesse dentro la categoria',
            self::CategoriaEPreventivo => 'Variazioni ammesse nella categoria, con vincolo al preventivo',
            self::Altro => 'Altro (regole descritte a parte)',
        };
    }

    /**
     * Un cambio di bene DENTRO la stessa categoria richiede una richiesta?
     *
     * E' la domanda che distingue i due regimi.
     */
    public function requiresRequestForItemChange(): bool
    {
        return match ($this) {
            self::DettaglioPreventivo => true,
            self::Categoria => false,
            self::CategoriaEPreventivo => true,

            /*
             * `altro` si comporta come il piu' restrittivo.
             *
             * «Regole da leggere a parte» non vuol dire «nessuna regola»:
             * finche' qualcuno non le ha lette, chiedere una variazione in
             * piu' costa una PEC, non chiederla costa la spesa.
             */
            self::Altro => true,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $opzioni = [];

        foreach (self::cases() as $caso) {
            $opzioni[$caso->value] = $caso->label();
        }

        return $opzioni;
    }
}
