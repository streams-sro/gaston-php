<?php

namespace StreamsSro\Gaston\Exception;

/**
 * Raised when the resource is in a state that forbids the request, e.g. deleting
 * media that is still being processed (HTTP 409).
 */
class ConflictException extends GastonApiException
{
}
