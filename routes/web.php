<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserImportController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\OrganizationTypeController;
use App\Http\Controllers\OrganizationUnitController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PumRequestController;
use App\Http\Controllers\PumApprovalWorkflowController;
use App\Http\Controllers\PumApprovalController;
use App\Models\OrganizationUnit;
use App\Models\Role;
use App\Models\User;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will be
| assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return redirect('/login');
});

// Authentication routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register']);
});

// SSO Routes (Browser SSO — Authorization Code Grant, lihat integration-guide.blade.php)
Route::get('/auth/sso/redirect', function (Request $request) {
    $state = Str::random(40);
    $request->session()->put('sso_state', $state);
    $query = http_build_query([
        'client_id' => config('services.sso.client_id'),
        'redirect_uri' => config('services.sso.redirect_uri'),
        'response_type' => 'code',
        'scope' => '',
        'state' => $state,
    ]);
    return redirect(rtrim((string) config('services.sso.base_url'), '/') . '/oauth/authorize?' . $query);
})->middleware('web')->name('auth.sso.redirect');

$ssoCallback = function (Request $request) {
    $expected = $request->session()->pull('sso_state');
    if ($request->filled('state') && $expected) {
        abort_unless(hash_equals($expected, (string) $request->state), 419, 'Invalid SSO state.');
    }
    $base = rtrim((string) config('services.sso.base_url'), '/');

    // 1) Tukar code -> access_token (form-encoded)
    $tokenResponse = Http::asForm()->acceptJson()->post($base . '/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => config('services.sso.client_id'),
        'client_secret' => config('services.sso.client_secret'),
        'redirect_uri' => config('services.sso.redirect_uri'),
        'code' => $request->code,
    ]);

    if (! $tokenResponse->successful()) {
        $body = $tokenResponse->json() ?? [];
        $errDetail = $body['error_description'] ?? $body['error'] ?? $body['message'] ?? ('HTTP ' . $tokenResponse->status());
        \Illuminate\Support\Facades\Log::error('SSO token exchange failed', ['status' => $tokenResponse->status(), 'body' => $body]);

        return redirect('/login')->withErrors(['sso' => 'Gagal mendapatkan token dari SSO: ' . $errDetail]);
    }

    $accessToken = $tokenResponse->json('access_token');

    // 2) Ambil profil user SSO. Respons berbentuk { status, data: {...} }
    try {
        $userResponse = Http::withToken($accessToken)->acceptJson()->get($base . '/api/user');
        $ssoUser = $userResponse->json('data') ?? $userResponse->json();
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::error('SSO User Fetch Exception', ['message' => $e->getMessage()]);
        return redirect('/login')->withErrors(['sso' => 'Koneksi ke SSO gagal: ' . $e->getMessage()]);
    }

    if (empty($ssoUser['nik'])) {
        return redirect('/login')->withErrors(['sso' => 'Gagal mengambil data user dari SSO. Akun SSO belum memiliki NIK.']);
    }

    // 3) Cocokkan user lokal: sso_id -> nik -> email (termasuk yang ter-soft-delete)
    $localUser = ! empty($ssoUser['id']) ? User::withTrashed()->where('sso_id', $ssoUser['id'])->first() : null;
    $localUser ??= User::withTrashed()->where('nik', $ssoUser['nik'])->first();
    $localUser ??= ! empty($ssoUser['email']) ? User::withTrashed()->where('email', $ssoUser['email'])->first() : null;

    // 4) Upsert + simpan password hash SSO (source of truth) + resolve role/unit lokal.
    //    users.email & users.username di PUM bersifat NOT NULL + unique -> fallback dari NIK.
    $attributes = [
        'sso_id' => $ssoUser['id'] ?? $localUser?->sso_id,
        'sso_sync_version' => $ssoUser['sync_version'] ?? $localUser?->sso_sync_version,
        'sso_synced_at' => now(),
        'nik' => $ssoUser['nik'],
        'name' => $ssoUser['name'],
        'email' => $ssoUser['email'] ?: ($localUser->email ?? (Str::slug($ssoUser['nik']) . '@sso.local')),
        'username' => $ssoUser['username'] ?: ($localUser->username ?? $ssoUser['nik']),
    ];
    if (is_string($ssoUser['password'] ?? null) && $ssoUser['password'] !== '') {
        $attributes['password'] = $ssoUser['password']; // hash dari SSO
    }

    // Role TIDAK diambil dari SSO: role dikelola lokal oleh PUM.
    // User baru mendapat role default lokal (SSO_DEFAULT_ROLE); user lama
    // mempertahankan role-nya (K1: role tidak pernah disinkronkan).
    if (! $localUser) {
        $defaultRoleName = config('services.sso.default_role');
        $defaultRole = null;
        if (is_string($defaultRoleName) && trim($defaultRoleName) !== '') {
            $defaultRole = Role::whereRaw('LOWER(name) = ?', [strtolower(trim($defaultRoleName))])->first()
                ?? Role::whereRaw('LOWER(display_name) = ?', [strtolower(trim($defaultRoleName))])->first();
        }
        if ($defaultRole) {
            $attributes['role_id'] = $defaultRole->id;
        }
    }

    // Organization unit: /api/user hanya memberi {id, name, type} (id SSO != id lokal) -> resolve by name.
    $unitName = $ssoUser['organization_unit']['name'] ?? null;
    if (is_string($unitName) && trim($unitName) !== '') {
        $unit = OrganizationUnit::whereRaw('LOWER(name) = ?', [strtolower(trim($unitName))])->first()
            ?? OrganizationUnit::whereRaw('LOWER(code) = ?', [strtolower(trim($unitName))])->first();
        if ($unit) {
            $attributes['organization_unit_id'] = $unit->id;
        }
    }

    if ($localUser) {
        if ($localUser->trashed()) {
            $localUser->restore();
        }
        $localUser->fill($attributes)->save();
    } else {
        $attributes['password'] = $attributes['password'] ?? bcrypt(Str::random(32));
        $localUser = User::create($attributes);
    }

    Auth::login($localUser, remember: true);
    $request->session()->regenerate();
    return redirect()->intended('/dashboard');
};

// Browser bisa memanggil salah satu bentuk path; Redirect URI di SSO = /auth/sso-callback.
Route::get('/auth/sso/callback', $ssoCallback)->middleware('web')->name('auth.sso.callback');
Route::get('/auth/sso-callback', $ssoCallback)->middleware('web');

// Protected routes
Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Profil + ubah password terpusat lewat main-sso (K2)
    Route::get('/profile', [ProfileController::class, 'index'])->name('profile.index');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password.update');
    

    // User Management routes
    Route::middleware('permission:manage_users')->group(function () {
        Route::resource('users', UserController::class);
        Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])
            ->name('users.password.reset');
        Route::get('users-import', [UserImportController::class, 'showImportForm'])->name('users.import');
        Route::post('users-import', [UserImportController::class, 'import'])->name('users.import.process');
        Route::get('users-import/template', [UserImportController::class, 'downloadTemplate'])->name('users.import.template');
    });

    // Role Management routes
    Route::middleware('permission:manage_roles')->group(function () {
        Route::resource('roles', RoleController::class);
    });

    // Permission Management routes
    Route::middleware('permission:manage_permissions')->group(function () {
        Route::resource('permissions', PermissionController::class);
    });

    // Organization Type Management routes
    Route::middleware('permission:manage_organization_types')->group(function () {
        Route::resource('organization-types', OrganizationTypeController::class);
    });

    // Organization Unit Management routes
    Route::middleware('permission:manage_organization_units')->group(function () {
        Route::resource('organization-units', OrganizationUnitController::class);
        
        // Member management routes
        Route::post('organization-units/{organization_unit}/members', [OrganizationUnitController::class, 'addMember'])
            ->name('organization-units.add-member');
        Route::delete('organization-units/{organization_unit}/members/{user}', [OrganizationUnitController::class, 'removeMember'])
            ->name('organization-units.remove-member');
        Route::patch('organization-units/{organization_unit}/head', [OrganizationUnitController::class, 'updateHead'])
            ->name('organization-units.update-head');
    });

    // PUM Routes - Standard User (Create, View Own, Edit Own, Delete Own)
    Route::middleware('permission:create_pum,manage_pum')->group(function () {
        Route::get('my-pum-requests', [PumRequestController::class, 'myRequests'])
            ->name('pum-requests.my-requests');
        Route::get('pum-requests/create', [PumRequestController::class, 'create'])
            ->name('pum-requests.create');
        Route::get('pum-requests/check-duplicate', [PumRequestController::class, 'checkDuplicate'])
            ->name('pum-requests.check-duplicate');
        Route::post('pum-requests', [PumRequestController::class, 'store'])
            ->name('pum-requests.store');
        Route::get('pum-requests/{pum_request}/edit', [PumRequestController::class, 'edit'])
            ->name('pum-requests.edit');
        Route::put('pum-requests/{pum_request}', [PumRequestController::class, 'update'])
            ->name('pum-requests.update');
        Route::patch('pum-requests/{pum_request}', [PumRequestController::class, 'update']);
        Route::delete('pum-requests/{pum_request}', [PumRequestController::class, 'destroy'])
            ->name('pum-requests.destroy');
        Route::post('pum-requests/{pum_request}/submit', [PumRequestController::class, 'submit'])
            ->name('pum-requests.submit');
    });

    // PUM Routes - Management (index, fulfill, export - for admins/managers)
    Route::middleware('permission:manage_pum')->group(function () {
        Route::get('pum-requests', [PumRequestController::class, 'index'])
            ->name('pum-requests.index');
        Route::get('pum-requests-trashed', [PumRequestController::class, 'trashed'])
            ->name('pum-requests.trashed');
        Route::delete('pum-requests/{id}/force-delete', [PumRequestController::class, 'forceDelete'])
            ->name('pum-requests.force-delete');

        Route::post('pum-requests/{pum_request}/fulfill', [PumRequestController::class, 'fulfill'])
            ->name('pum-requests.fulfill');
        Route::get('pum-requests-export', [PumRequestController::class, 'export'])
            ->name('pum-requests.export');
    });



    // PUM Routes - View detail (for manage_pum, approve_pum, AND create_pum)
    Route::middleware('permission:manage_pum,approve_pum,create_pum')->group(function () {
        Route::get('pum-requests/{pum_request}', [PumRequestController::class, 'show'])
            ->name('pum-requests.show');
    });

    // PUM Routes - Approval actions (for approvers)
    Route::middleware('permission:approve_pum')->group(function () {
        Route::post('pum-requests/{pum_request}/approve', [PumRequestController::class, 'approve'])
            ->name('pum-requests.approve');
        Route::post('pum-requests/{pum_request}/reject', [PumRequestController::class, 'reject'])
            ->name('pum-requests.reject');
    });

    // PUM print route (accessible to all PUM permission holders)
    Route::middleware('permission:manage_pum,approve_pum,create_pum')->group(function () {
        Route::get('pum-requests/{pum_request}/print', [PumRequestController::class, 'print'])
            ->name('pum-requests.print');
    });

    // User QR Code route (all authenticated users)
    Route::get('users/{user}/qrcode', [UserController::class, 'qrcode'])
        ->name('users.qrcode');

    // PUM Workflow Management Routes
    Route::middleware('permission:manage_pum_workflows')->group(function () {
        Route::resource('pum-workflows', PumApprovalWorkflowController::class);
        Route::post('pum-workflows/{pum_workflow}/set-default', [PumApprovalWorkflowController::class, 'setDefault'])
            ->name('pum-workflows.set-default');
    });

    // PUM Approvals Routes (for approvers)
    Route::middleware('permission:approve_pum')->group(function () {
        Route::get('pum-approvals', [PumApprovalController::class, 'index'])
            ->name('pum-approvals.index');
    });

    // PUM Release Routes (for release users)
    Route::middleware('permission:approve_pum_release')->group(function () {
        Route::get('pum-releases', [\App\Http\Controllers\PumReleaseController::class, 'index'])
            ->name('pum-releases.index');
    });

});

// Public Signed Route for Mobile Printing (Temporary) - Outside of auth
Route::get('pum-requests/{pum_request}/print-signed', [\App\Http\Controllers\PumRequestController::class, 'print'])
    ->middleware('signed')
    ->name('pum-requests.print-signed');
