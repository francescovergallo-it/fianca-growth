<?php

namespace App\Services\Documents\Import;

use App\Models\ImportBatch;
use App\Models\User;
use App\Services\Drive\GoogleDriveBrowser;
use App\Services\Drive\GoogleDriveVisuraFetcher;

/**
 * Una cartella del Drive condiviso, letta ricorsivamente.
 *
 * Riusa i servizi Drive che la piattaforma ha già: la navigazione per
 * elencare, lo scaricamento per id per procurare il file. Ogni file finisce in
 * un file temporaneo e da lì entra dalla stessa porta di un caricamento
 * qualunque — con i controlli sul tipo reale, sull'estratto conto oscurato,
 * sull'antivirus.
 *
 * Due limiti, dichiarati:
 *
 * - la navigazione legge al massimo 100 elementi per cartella (è il limite
 *   del servizio esistente). Una cartella più grande va divisa in
 *   sottocartelle: il resoconto lo dice quando il limite è raggiunto;
 * - la profondità è limitata a 6 livelli, perché una scorciatoia che punta a
 *   una cartella superiore farebbe girare l'import in tondo.
 */
class DriveFolderSource implements ImportSource
{
    private const PROFONDITA_MASSIMA = 6;

    private const LIMITE_PER_CARTELLA = 100;

    /** @var array<int, string> */
    private array $problemi = [];

    /** @var array<int, string> */
    private array $temporanei = [];

    /**
     * @param  array<int, string>  $estensioni  le estensioni da scaricare: non si scarica quello che poi si scarterebbe
     */
    public function __construct(
        private readonly string $folderId,
        private readonly GoogleDriveBrowser $browser,
        private readonly GoogleDriveVisuraFetcher $fetcher,
        private readonly ?User $user,
        private readonly array $estensioni,
    ) {}

    public function origin(): string
    {
        return ImportBatch::SOURCE_DRIVE;
    }

    public function label(): string
    {
        return $this->folderId;
    }

    public function files(): iterable
    {
        $visitate = [];

        yield from $this->cartella($this->folderId, '', 0, $visitate);
    }

    /**
     * @param  array<string, bool>  $visitate
     * @return iterable<int, array{name: string, path: string}>
     */
    private function cartella(string $id, string $percorso, int $livello, array &$visitate): iterable
    {
        if (isset($visitate[$id])) {
            return;
        }

        $visitate[$id] = true;

        if ($livello > self::PROFONDITA_MASSIMA) {
            $this->problemi[] = sprintf('«%s»: troppo in profondità, non letta.', $percorso ?: $id);

            return;
        }

        $voci = $this->browser->browse('file', $id, $this->user, 'shared_drives');

        if (count($voci) >= self::LIMITE_PER_CARTELLA) {
            $this->problemi[] = sprintf(
                '«%s»: contiene %d elementi o più, e se ne leggono al massimo %d. Dividila in sottocartelle.',
                $percorso ?: 'cartella principale',
                self::LIMITE_PER_CARTELLA,
                self::LIMITE_PER_CARTELLA
            );
        }

        foreach ($voci as $voce) {
            $nome = (string) ($voce['name'] ?? '');

            if (($voce['is_folder'] ?? false) === true) {
                $destinazione = (string) ($voce['target_id'] ?? '') !== '' ? (string) $voce['target_id'] : (string) $voce['id'];

                yield from $this->cartella($destinazione, ltrim($percorso.'/'.$nome, '/'), $livello + 1, $visitate);

                continue;
            }

            $estensione = mb_strtolower(pathinfo($nome, PATHINFO_EXTENSION));

            if (! in_array($estensione, $this->estensioni, true) || str_starts_with($nome, '~$')) {
                continue;
            }

            $file = $this->fetcher->fetchDocumentByFileId((string) $voce['id']);

            if ($file === null) {
                $this->problemi[] = sprintf(
                    '%s: non scaricato (%s).',
                    $nome,
                    $this->fetcher->getLastFailureReason() ?? 'motivo non indicato'
                );

                continue;
            }

            $temporaneo = tempnam(sys_get_temp_dir(), 'drive-import-');

            if ($temporaneo === false || file_put_contents($temporaneo, $file['content']) === false) {
                $this->problemi[] = sprintf('%s: non salvato in locale.', $nome);

                continue;
            }

            $this->temporanei[] = $temporaneo;

            yield ['name' => $nome, 'path' => $temporaneo, 'drive_file_id' => (string) $voce['id']];
        }
    }

    public function problems(): array
    {
        return $this->problemi;
    }

    public function __destruct()
    {
        foreach ($this->temporanei as $file) {
            @unlink($file);
        }
    }
}
