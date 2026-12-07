<?php
declare(strict_types=1);

namespace Reports\Services;

use RuntimeException;

/**
 * A change to a form's draft was refused because the form's versions are not as the designer last saw them:
 * someone else saved the draft, published it or threw it away in the meantime. Nothing was saved. The
 * message says so in words a designer can act on.
 */
final class FormVersionConflictException extends RuntimeException
{
}
