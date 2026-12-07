<?php

namespace App\Support;

/**
 * Feature code guarding the day book "delete" (void) action.
 *
 * Voiding never hard-deletes a voucher: it flags it void and posts a Reversing
 * Journal (voucher type 1009), so the right is named after the workflow.
 *
 * Seeded by Modules\Voucher\Database\Seeders\VoucherVoidFeatureSeeder and
 * assignable per role through Roles & Permissions. Roles in
 * RequireFeaturePermission::SUPERADMIN_ROLE_CODES (Super Admin / Admin / Developer)
 * always have it, whatever the role grants say.
 *
 * Keep in sync with the frontend FEATURES map
 * (sharma-frontend/src/data/features.ts) and the day book row actions.
 */
class VoucherVoidFeatures
{
    /** Delete (void) a voucher — posts its reversing journal. */
    public const VOID = 'VOUCHER_VOID';
}
