<?php

namespace App\Http\Controllers\Admin\Auth;

use App\Http\Controllers\Concerns\BuildsAdminAuthResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Auth\LoginRequest;
use App\Http\Resources\AdminResource;
use App\Services\AccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthenticatedSessionController extends Controller
{
    use BuildsAdminAuthResponse;

    public function store(LoginRequest $request): JsonResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $admin = Auth::guard('admin')->user();

        return response()->json($this->adminAuthPayload($admin));
    }

    public function destroy(Request $request): JsonResponse
    {
        Auth::guard('admin')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Logged out.']);
    }

    public function show(Request $request): JsonResponse
    {
        $admin = Auth::guard('admin')->user()->load(['packages.roles', 'packages.features', 'packages.permissions']);

        $access = app(AccessService::class);

        return response()->json([
            'admin' => new AdminResource($admin),
            'access' => [
                'isGlobal' => $access->isGlobal($admin),
                'roles' => $access->effectiveRoles($admin),
                'features' => (object) $access->effectiveFeatureActions($admin),
                'permissionKeys' => $access->effectivePermissionKeys($admin),
            ],
            'redirectTo' => '/admin',
        ]);
    }
}
