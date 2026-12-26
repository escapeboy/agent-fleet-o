<?php

namespace App\Domain\Search\Exceptions;

use RuntimeException;

/**
 * Thrown when the configured web-search provider cannot run because of a
 * configuration problem (missing URL/key) or an unusable response. Callers
 * surface this as a failed-precondition, not a crash. Temporary failures use the
 * WebSearchRequestFailedException subclass, surfaced as unavailable.
 */
class WebSearchUnavailableException extends RuntimeException {}
