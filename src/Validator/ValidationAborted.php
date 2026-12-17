<?php

declare(strict_types=1);

namespace GraphQL\Validator;

use Exception;

/**
 * Thrown by ValidationContext once validation exceeds its error, fragment work, field comparison work or field conflict limit,
 * which aborts validation. OverlappingFieldsCanBeMerged also throws it internally to stop
 * its own comparisons once they nest too deeply; it catches it and reports an error.
 */
class ValidationAborted extends Exception
{
}
