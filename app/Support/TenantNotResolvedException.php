<?php

namespace App\Support;

use RuntimeException;

/**
 * Thrown when code needs the current tenant but runs without a signed-in
 * user and without TenantContext::runAs().
 */
class TenantNotResolvedException extends RuntimeException
{
}
