<?php

namespace App\Enums;

enum BloodTypeStatus: string
{
    case Unknown = 'unknown';
    case SelfReported = 'self_reported';
    case Verified = 'verified';
}
