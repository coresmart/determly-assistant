<?php

namespace Coresmart\DetermlyAssistant\Enums;

/**
 * The user's answer on an approval card.
 */
enum Decision: string
{
    case Approved = 'approved';
    case Denied = 'denied';
}
