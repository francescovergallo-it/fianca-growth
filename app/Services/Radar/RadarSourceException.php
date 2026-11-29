<?php

namespace App\Services\Radar;

use RuntimeException;

/**
 * Una fonte del radar non ha risposto o non si è fatta leggere.
 *
 * Non ferma il giro: la fonte si segna KO e si passa alla successiva.
 */
class RadarSourceException extends RuntimeException {}
