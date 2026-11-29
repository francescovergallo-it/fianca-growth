<?php

namespace App\Services\Hub;

use RuntimeException;

/**
 * L'hub non si raggiunge, o Growth non è configurato per raggiungerlo.
 *
 * Distinta da una risposta negativa dell'hub: «l'hub non risponde» e
 * «password sbagliata» hanno rimedi opposti, e confonderli fa ridigitare la
 * password a chi non ha sbagliato niente.
 */
class HubUnavailable extends RuntimeException {}
