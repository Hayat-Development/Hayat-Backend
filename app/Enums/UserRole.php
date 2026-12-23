<?php

namespace App\Enums;

enum UserRole: string
{
    case Donor = 'donor';
    case SystemAdmin = 'system_admin';
    case OrganizationRepresentative = 'organization_representative';
    case BloodBankRep = 'bank_rep';
    case BankStaff = 'bank_staff';
}
