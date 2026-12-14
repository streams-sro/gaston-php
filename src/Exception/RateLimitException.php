<?php

namespace StreamsSro\Gaston\Exception;

/**
 * Raised when the file/API limit or the monthly quota of full source downloads
 * is exhausted (HTTP 429).
 */
class RateLimitException extends GastonApiException
{
}