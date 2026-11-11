<?php

namespace App\Enums;

enum UserRole: string
{
    case Donor = 'donor';
    case SystemAdmin = 'system_admin';
    case OrganizationRepresentative = 'organization_representative';
}
