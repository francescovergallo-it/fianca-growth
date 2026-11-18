<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * L'id di Drive di ogni nodo dell'archivio.
 *
 * Esiste per non **cercare le cartelle per nome**. Cercare funziona finché non
 * esistono due cartelle con nomi simili — «Fatture» e «Fatture 2025», una
 * creata a mano — e da quel momento i documenti si dividono fra le due senza
 * che nessuno lo noti. Con l'id salvato, il percorso si calcola.
 *
 * `owner_type` + `owner_id` identificano a chi appartiene il nodo: un'azienda,
 * una commessa, una pratica, oppure lo studio. `node` è lo slug stabile di
 * `DriveFolderBlueprint`: `client.anagrafica.visure`,
 * `application.domanda.prodotto`.
 *
 * Niente NULL in chiave
 * ---------------------
 * I nodi dello studio non hanno un proprietario, ma `owner_type` resta
 * `'studio'` e `owner_id` resta `0` invece di essere nulli: in SQLite come in
 * MariaDB **un indice unico ammette più NULL**, quindi con una chiave nullabile
 * il vincolo non vincolerebbe proprio le righe dello studio — e `00 Studio`
 * verrebbe creata due volte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drive_folders', function (Blueprint $table): void {
            $table->id();
            $table->string('tenant_id')->default('default');

            // 'studio' | il morph class di Client, Project, GrantApplication.
            $table->string('owner_type');
            $table->unsignedBigInteger('owner_id')->default(0);

            $table->string('node', 80);

            $table->string('drive_folder_id', 128);

            /*
             * Il nome con cui è stata creata.
             *
             * Serve alla diagnostica, non alla ricerca: se qualcuno rinomina la
             * cartella su Drive l'id resta valido e qui si vede che il nome non
             * corrisponde più. Fidarsi di questo campo per ritrovare la
             * cartella riporterebbe al problema che la tabella elimina.
             */
            $table->string('name');

            // Adottata da una cartella preesistente invece che creata: utile a
            // capire, al primo provisioning, cosa c'era già sul Drive.
            $table->boolean('adopted')->default(false);

            $table->timestamps();

            $table->unique(['owner_type', 'owner_id', 'node'], 'drive_folders_owner_node_unique');
            $table->index('drive_folder_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drive_folders');
    }
};
