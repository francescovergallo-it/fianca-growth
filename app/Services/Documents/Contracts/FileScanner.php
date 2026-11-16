<?php

namespace App\Services\Documents\Contracts;

/**
 * Scansione antivirus di un file caricato.
 *
 * Esiste come interfaccia con una sola implementazione no-op per una ragione
 * precisa: i file che arrivano qui li carica il CLIENTE dal suo computer, e
 * finiscono in una cartella che poi lo staff apre. Il giorno in cui si decide
 * di installare ClamAV, deve bastare registrare un'altra implementazione nel
 * container — non modificare il flusso di caricamento.
 *
 * Il contratto è deliberatamente minimo: un percorso, un verdetto.
 */
interface FileScanner
{
    /**
     * Esamina il file e restituisce il verdetto.
     *
     * NON deve lanciare eccezioni per un file sospetto: il verdetto fa parte
     * del risultato normale. Le eccezioni sono riservate ai guasti dello
     * scanner stesso, e in quel caso l'esito è `failed`, non `clean`:
     * trattare un guasto come «pulito» sarebbe il modo più diretto per far
     * passare un file infetto.
     */
    public function scan(string $absolutePath): ScanVerdict;
}
