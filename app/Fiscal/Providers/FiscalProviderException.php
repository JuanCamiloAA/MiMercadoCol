<?php

namespace App\Fiscal\Providers;

use RuntimeException;

/** Algo que el conector no ofrece o no puede hacer, con un mensaje apto para la pantalla. */
class FiscalProviderException extends RuntimeException {}
