<?php

namespace App\Domain\Crew\Exceptions;

use RuntimeException;

/** A limit refused creating a crew from a template. The message can be shown to the user. */
class CrewTemplateLimitException extends RuntimeException {}
