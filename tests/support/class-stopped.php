<?php
/**
 * End of a request.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use Exception;

/**
 * Thrown where WordPress would send a redirect or end the request.
 */
final class Stopped extends Exception {}
