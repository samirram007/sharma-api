<?php

namespace Modules\Voucher\Database\Seeders;

use App\Support\VoucherVoidFeatures;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Modules\AppModuleFeature\Models\AppModuleFeature;
use Modules\RolePermission\Models\RolePermission;

/**
 * Seeds the day book delete (void) feature so it shows up in Roles &
 * Permissions and can be granted per role:
 *
 *   VOUCHER_VOID — delete (void) a voucher from the day book
 *
 * Admin and Developer hold it out of the box (Developer and Super Admin also
 * bypass our feature checks entirely); the grant keeps the Roles &
 * Permissions screen showing it ticked for both. Every other role is opt-in.
 *
 * Idempotent: firstOrCreate on the code + updateOrCreate on the grant.
 */
class VoucherVoidFeatureSeeder extends Seeder
{
    public const FEATURES = [
        VoucherVoidFeatures::VOID => [
            'name' => 'Voucher Void (Delete)',
            'description' => 'Delete (void) a voucher from the day book — posts the reversing journal.',
            'roles' => ['ADMIN', 'DEVELOPER'],
        ],
    ];

    public function run(): void
    {
        $appModuleId = $this->resolveAppModuleId();

        foreach (self::FEATURES as $code => $feature) {
            $model = AppModuleFeature::firstOrCreate(
                ['code' => $code],
                [
                    'app_module_id' => $appModuleId,
                    'name' => $feature['name'],
                    'description' => $feature['description'],
                    'icon' => 'Ban',
                ]
            );

            $roleIds = DB::table('roles')
                ->whereIn('code', $feature['roles'])
                ->pluck('id');

            foreach ($roleIds as $roleId) {
                RolePermission::updateOrCreate(
                    ['role_id' => $roleId, 'app_module_feature_id' => $model->id],
                    ['is_allowed' => true]
                );
            }
        }

        $this->command?->info('VoucherVoidFeatureSeeder: '.count(self::FEATURES).' feature(s) ensured.');
    }

    /**
     * Attach the feature to the module the Day Book menu lives in, so the
     * Roles & Permissions screen groups it with the transaction features.
     */
    private function resolveAppModuleId(): int
    {
        $existing = AppModuleFeature::query()
            ->whereIn('code', ['DAYBOOK_MENU_VIEW', 'FREIGHT_MENU_VIEW'])
            ->value('app_module_id');

        return (int) ($existing ?? AppModuleFeature::query()->min('app_module_id'));
    }
}
