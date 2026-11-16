<?php

namespace App\Http\Requests;

/**
 * Le regole di coerenza sono le stesse della creazione: un bando modificato
 * male fa gli stessi danni di un bando inserito male.
 */
class UpdateGrantProgramRequest extends StoreGrantProgramRequest {}
