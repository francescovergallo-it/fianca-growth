<?php

namespace App\Services\Drive;

/**
 * Dove vivono i file: Drive condiviso o Drive personale.
 *
 * **Unico punto che lo decide.** Prima le opzioni richieste dall'API per i
 * Drive condivisi (`supportsAllDrives`, `includeItemsFromAllDrives`,
 * `corpora`, `driveId`) erano ripetute in nove punti e **dimenticate in due**:
 * i `files->create` dell'uploader non le avevano, quindi navigare e scaricare
 * avrebbe funzionato e **caricare un documento no**. Ripeterle è il motivo per
 * cui si dimenticano.
 *
 * Perché il Drive condiviso
 * -------------------------
 * Con l'impersonazione i file stanno nel Drive **personale** di una persona: il
 * giorno in cui quell'account cambia o viene disattivato, la piattaforma perde
 * l'accesso a tutti i documenti dei clienti. Un Drive condiviso appartiene
 * all'organizzazione.
 *
 * Il Drive condiviso esclude l'impersonazione
 * -------------------------------------------
 * Quando `GOOGLE_DRIVE_SHARED_DRIVE_ID` è impostato, `setSubject()` **non** si
 * chiama, anche se `GOOGLE_DRIVE_IMPERSONATED_USER` è pieno. Il service
 * account accede come sé stesso, in quanto membro del Drive condiviso:
 * impersonare un utente che di quel Drive non è membro farebbe rispondere 404
 * a tutto, e sembrerebbe un errore del codice.
 *
 * Entrambe le modalità restano funzionanti: con l'id vuoto il comportamento è
 * identico a prima. Un passaggio in cui l'unica strada è avanti non è un
 * passaggio, è un salto.
 */
class GoogleDriveContext
{
    /**
     * L'id del Drive condiviso, o null.
     *
     * Gli id dei Drive condivisi cominciano per `0A`: è l'id della radice del
     * Drive, non di una cartella dentro.
     */
    public function sharedDriveId(): ?string
    {
        $id = config('services.google_drive.shared_drive_id');

        return is_string($id) && trim($id) !== '' ? trim($id) : null;
    }

    public function usesSharedDrive(): bool
    {
        return $this->sharedDriveId() !== null;
    }

    /**
     * L'utente da impersonare, o null se non si impersona.
     */
    public function impersonatedUser(): ?string
    {
        if ($this->usesSharedDrive()) {
            return null;
        }

        $subject = config('services.google_drive.impersonated_user');

        return is_string($subject) && trim($subject) !== '' ? trim($subject) : null;
    }

    /**
     * La radice da cui parte la navigazione.
     *
     * Con un Drive condiviso è il Drive stesso: mostrare `root` esporrebbe il
     * Drive personale del service account, che è vuoto e confonde.
     */
    public function rootId(): string
    {
        return $this->sharedDriveId() ?? 'root';
    }

    /**
     * Le origini navigabili nel selettore.
     *
     * Con un Drive condiviso restano solo i Drive condivisi: «Condivisi con
     * me» e «Il mio computer» sono concetti del Drive personale, e in questa
     * modalità sarebbero tab sempre vuoti.
     *
     * @return array<int, string>
     */
    public function browsableSources(): array
    {
        return $this->usesSharedDrive()
            ? ['shared_drives']
            : ['my_drive', 'shared_drives', 'shared_with_me', 'computers'];
    }

    public function allowsSource(string $source): bool
    {
        return in_array($source, $this->browsableSources(), true);
    }

    /**
     * Opzioni per le LETTURE che elencano file (`files.list`).
     *
     * `corpora` + `driveId` restringono la ricerca al Drive condiviso: senza,
     * l'API cerca nel Drive personale del service account e non trova niente.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function listOptions(array $extra = []): array
    {
        $options = [
            'supportsAllDrives' => true,
            'includeItemsFromAllDrives' => true,
        ];

        $driveId = $this->sharedDriveId();

        if ($driveId !== null) {
            $options['corpora'] = 'drive';
            $options['driveId'] = $driveId;
        }

        return [...$options, ...$extra];
    }

    /**
     * Opzioni per le operazioni su un singolo file: lettura, scrittura,
     * creazione, spostamento.
     *
     * Solo `supportsAllDrives`: `corpora` e `driveId` valgono per le ricerche
     * e l'API li rifiuta qui.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function fileOptions(array $extra = []): array
    {
        return ['supportsAllDrives' => true, ...$extra];
    }

    /**
     * Riepilogo per la diagnostica.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'mode' => $this->usesSharedDrive() ? 'shared_drive' : 'personal_drive',
            'shared_drive_id' => $this->sharedDriveId(),
            'impersonated_user' => $this->impersonatedUser(),
            'impersonating' => $this->impersonatedUser() !== null,
        ];
    }
}
