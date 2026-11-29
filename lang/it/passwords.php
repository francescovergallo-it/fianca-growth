<?php

/*
 * I messaggi del ripristino della password, in italiano.
 *
 * `user` dice apertamente che l'indirizzo non corrisponde a nessun account,
 * come faceva il messaggio inglese di prima: chi sbaglia indirizzo lo scopre
 * subito invece di aspettare un'email che non arriverà. Il prezzo è che
 * chiunque può verificare se un indirizzo ha un account; se lo si vuole
 * evitare, va cambiato anche PasswordResetLinkController, che oggi tratta
 * questo caso come un errore del campo.
 */
return [
    'reset' => 'Password cambiata. Ora puoi accedere con quella nuova.',
    'sent' => 'Ti abbiamo mandato il link per scegliere una nuova password. Controlla la posta, anche nello spam.',
    'throttled' => 'Hai già chiesto un link poco fa: aspetta un minuto e riprova.',
    'token' => 'Il link non è più valido: è scaduto o è già stato usato. Chiedine uno nuovo.',
    'user' => 'Nessun account con questo indirizzo. Scrivi quello con cui accedi alla piattaforma.',
];
