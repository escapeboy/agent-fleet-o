<?php

namespace App\Domain\Crew\Exceptions;

use RuntimeException;

/**
 * Thrown when a crew execution is not in a status that allows the requested
 * transition (for example pausing a completed run or resuming a running one).
 */
class InvalidCrewExecutionStateException extends RuntimeException {}
