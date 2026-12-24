<?php

namespace App\Services\Grants\Reading;

use RuntimeException;

/** Uno scaricamento non riuscito, con un motivo da mostrare così com'è. */
class DownloadRefused extends RuntimeException {}
