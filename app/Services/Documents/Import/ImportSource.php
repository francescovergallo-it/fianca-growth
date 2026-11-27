<?php

namespace App\Services\Documents\Import;

/**
 * Da dove arrivano i file di un import.
 *
 * Due sorgenti oggi: una cartella locale (dove il personale ha copiato i file
 * dal NAS) e una cartella del Drive condiviso. Le regole dell'import —
 * riconoscimento dal nome, nessun abbinamento, registro, annullamento — sono
 * le stesse per tutte e due, e stanno in DocumentFolderImporter: una sorgente
 * sa solo elencare e procurare i file.
 */
interface ImportSource
{
    /** 'cartella' oppure 'drive': finisce nel registro dell'import. */
    public function origin(): string;

    /** Da dove, detto a una persona: il percorso o la cartella del Drive. */
    public function label(): string;

    /**
     * I file, ognuno già disponibile come file locale.
     *
     * @return iterable<int, array{name: string, path: string}>
     */
    public function files(): iterable;

    /**
     * I file che la sorgente non è riuscita a procurare, con il motivo.
     *
     * Un file che non arriva non deve sparire dal resoconto: «importati 40»
     * su una cartella di 45 senza dire degli altri 5 è un archivio incompleto
     * con l'aria di uno completo.
     *
     * @return array<int, string>
     */
    public function problems(): array;
}
