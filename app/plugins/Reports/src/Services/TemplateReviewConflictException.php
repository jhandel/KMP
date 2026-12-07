<?php
declare(strict_types=1);

namespace Reports\Services;

use RuntimeException;

/**
 * A submission to the template library was not pending any more when its review was claimed: another
 * platform admin published or declined it first. Nothing was changed by this review.
 */
final class TemplateReviewConflictException extends RuntimeException
{
}
