<?php

namespace Coresmart\DetermlyAssistant\Exceptions;

use LogicException;

/**
 * Two packages (or a package and the app) claim the same name, or a plugin
 * breaks the naming rules. Thrown in local and test runs; reported in
 * production, where the first registration stays.
 */
class RegistrationConflict extends LogicException {}
