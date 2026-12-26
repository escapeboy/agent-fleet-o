<?php

namespace App\Domain\Search\Exceptions;

/**
 * Thrown on a temporary upstream failure (unreachable, HTTP 5xx or 429) that is
 * worth a retry. Callers surface this as unavailable.
 */
class WebSearchRequestFailedException extends WebSearchUnavailableException {}
