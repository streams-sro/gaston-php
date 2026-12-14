<?php

namespace StreamsSro\Gaston\Exception;

/**
 * Raised when the token is invalid, the user is disabled or the plan does not
 * allow the request (HTTP 403).
 */
class AuthenticationException extends GastonApiException
{
}