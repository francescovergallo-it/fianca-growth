<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    /**
     * Rende disponibile $this->authorize() in tutti i controller.
     * Le autorizzazioni passano dalle policy in app/Policies, che negano
     * per default.
     */
    use AuthorizesRequests;
}
