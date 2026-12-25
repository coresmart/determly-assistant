<?php

namespace Coresmart\DetermlyAssistant\Exceptions;

use RuntimeException;

/**
 * Thrown by a tool to refuse a call for a reason the user may hear. The
 * model gets "Not done: {message}"; nothing is reported.
 */
class Refused extends RuntimeException {}
