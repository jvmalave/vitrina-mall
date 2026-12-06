<?php

declare(strict_types=1);

namespace App\Exceptions\Tenancy;

use RuntimeException;

/**
 * Excepción lanzada cuando falla el aprovisionamiento transaccional de un inquilino
 * tras haberse ejecutado la compensación DROP SCHEMA CASCADE (RN-E02-01.1).
 */
final class ProvisioningException extends RuntimeException
{
}
