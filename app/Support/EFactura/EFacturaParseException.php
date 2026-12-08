<?php

namespace App\Support\EFactura;

use RuntimeException;

/**
 * The uploaded file is not a readable e-Factura invoice. The message is
 * shown to the user as is, so it is written in Romanian.
 */
class EFacturaParseException extends RuntimeException
{
}
