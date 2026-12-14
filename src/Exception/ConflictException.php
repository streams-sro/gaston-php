<?php

namespace StreamsSro\Gaston\Exception;

/**
 * Raised when the resource is in a state that forbids the request, e.g. deleting
 * media that is still being processed or adding a source you already have
 * (HTTP 409).
 */
class ConflictException extends GastonApiException
{
}
