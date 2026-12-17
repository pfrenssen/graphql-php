<?php

declare(strict_types=1);

namespace GraphQL\Validator;

use Exception;

/**
 * Thrown by ValidationContext::reportError() once validation exceeds its error limit.
 */
class ValidationAborted extends Exception
{
}
