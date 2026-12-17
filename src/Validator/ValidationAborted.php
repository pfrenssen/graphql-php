<?php

declare(strict_types=1);

namespace GraphQL\Validator;

use Exception;

/**
 * Thrown by ValidationContext once validation exceeds its error or fragment work limit.
 */
class ValidationAborted extends Exception
{
}
