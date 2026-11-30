<?php

namespace Zipavlin\Redline\Enums;

/**
 * How much detail an event carries, quietest first; a feed filters its
 * timeline by this.
 */
enum EventLevel: int
{
    case KEY = 1;
    case PEOPLE = 2;
    case CONTENT = 3;
    case EVERYTHING = 4;
}
