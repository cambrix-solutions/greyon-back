<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Resources\AdminResource;
use App\Models\Admin;
use App\Services\AccessService;

/**
 * Auth responses (login, Google exchange, direct People create) that the SPA
 * needs to route staff into the admin dashboard instead of the public site.
 */
trait BuildsAdminAuthResponse
{
    /**
     * @return array{admin: AdminResource, access: array<string, mixed>, redirectTo: string}
     */
    protected function adminAuthPayload(Admin $admin): array
    {
        $admin->loadMissing(['packages.roles', 'packages.features', 'packages.permissions']);
        $access = app(AccessService::class);

        return [
            'admin' => new AdminResource($admin),
            'access' => [
                'isGlobal' => $access->isGlobal($admin),
                'roles' => $access->effectiveRoles($admin),
                'features' => (object) $access->effectiveFeatureActions($admin),
                'permissionKeys' => $access->effectivePermissionKeys($admin),
            ],
            // SPA: if this is present, send the user to the admin panel.
            'redirectTo' => '/admin',
        ];
    }
}
