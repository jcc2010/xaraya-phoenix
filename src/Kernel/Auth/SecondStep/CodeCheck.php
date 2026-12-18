<?php

declare(strict_types=1);

namespace Xaraya\Kernel\Auth\SecondStep;

enum CodeCheck
{
    case Right;
    case Wrong;
    /** Too many wrong codes: this one was not looked at. */
    case Locked;
}
