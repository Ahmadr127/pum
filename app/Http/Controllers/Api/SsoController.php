<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrganizationUnit;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SsoController extends Controller
{
    /**
     * Handle SSO Login from Main SSO Token.
     */
    public function loginViaToken(Request $request)
    {
        $request->validate([
            'access_token' => 'required|string',
        ]);

        $ssoBaseUrl = rtrim((string) config('services.sso.base_url', 'http://127.0.0.1:8000'), '/');

        try {
            $response = Http::withToken($request->access_token)
                ->acceptJson()
                ->get($ssoBaseUrl . '/api/user');

            if ($response->failed()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Invalid SSO token or SSO server unreachable.',
                    'details' => $response->body(),
                ], 401);
            }

            $ssoUser = $response->json();
            $ssoUserData = $ssoUser['data'] ?? $ssoUser;

            if (empty($ssoUserData['nik'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'SSO user does not have a NIK. Cannot authenticate.',
                ], 422);
            }

            $nik = trim((string) $ssoUserData['nik']);
            $name = trim((string) ($ssoUserData['name'] ?? 'User SSO'));
            $email = isset($ssoUserData['email']) ? trim((string) $ssoUserData['email']) : null;
            $username = isset($ssoUserData['username']) ? trim((string) $ssoUserData['username']) : null;
            $ssoId = isset($ssoUserData['id']) ? (int) $ssoUserData['id'] : null;
            $syncVersion = isset($ssoUserData['sync_version']) ? (int) $ssoUserData['sync_version'] : null;

            // Cocokkan lokal: sso_id -> nik -> email -> username (termasuk soft-deleted)
            $user = $ssoId ? User::withTrashed()->where('sso_id', $ssoId)->first() : null;
            $user ??= User::withTrashed()->where('nik', $nik)->first();
            $user ??= $email ? User::withTrashed()->where('email', $email)->first() : null;
            $user ??= $username ? User::withTrashed()->where('username', $username)->first() : null;

            $attributes = [
                'sso_id' => $ssoId ?: $user?->sso_id,
                'sso_sync_version' => $syncVersion ?? $user?->sso_sync_version,
                'sso_synced_at' => now(),
                'nik' => $nik,
                'name' => $name,
                'email' => $email ?: ($user->email ?? (Str::slug($nik) . '@sso.local')),
                'username' => $username ?: ($user->username ?? $nik),
            ];

            $ssoPassword = $ssoUserData['password'] ?? null;
            if (is_string($ssoPassword) && $ssoPassword !== '') {
                $attributes['password'] = $ssoPassword;
            }

            // Role TIDAK diambil dari SSO: role dikelola lokal oleh PUM.
            // User baru mendapat role default lokal; user lama mempertahankan role-nya.
            if (! $user) {
                $defaultRole = $this->defaultRole();
                if ($defaultRole) {
                    $attributes['role_id'] = $defaultRole->id;
                }
            }

            // Organization unit: /api/user hanya memberi {id, name, type} (id SSO != id lokal) -> resolve by name.
            $unitName = $ssoUserData['organization_unit']['name'] ?? null;
            if (is_string($unitName) && trim($unitName) !== '') {
                $unit = OrganizationUnit::whereRaw('LOWER(name) = ?', [strtolower(trim($unitName))])->first()
                    ?? OrganizationUnit::whereRaw('LOWER(code) = ?', [strtolower(trim($unitName))])->first();
                if ($unit) {
                    $attributes['organization_unit_id'] = $unit->id;
                }
            }

            if ($user) {
                if ($user->trashed()) {
                    $user->restore();
                }
                $user->fill($attributes)->save();
            } else {
                $attributes['password'] = $attributes['password'] ?? bcrypt(Str::random(32));
                $user = User::create($attributes);
            }

            $token = $user->createToken('PUM API Token')->plainTextToken;
            $permissions = $user->role ? $user->role->permissions->pluck('name')->toArray() : [];

            return response()->json([
                'status' => 'success',
                'message' => 'SSO Login successful',
                'data' => [
                    'user' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email,
                        'username' => $user->username,
                        'nik' => $user->nik ?? null,
                        'role' => $user->role?->name,
                        'organization_unit_id' => $user->organization_unit_id,
                        'organization_unit_name' => $user->organizationUnit?->name,
                    ],
                    'permissions' => $permissions,
                    'access_token' => $token,
                    'token_type' => 'Bearer',
                ],
            ], 200);
        } catch (\GuzzleHttp\Exception\ConnectException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'SSO server is unreachable. Connection refused.',
                'error' => $e->getMessage(),
            ], 500);
        } catch (\Throwable $e) {
            Log::error('SSO loginViaToken failed', ['message' => $e->getMessage()]);

            return response()->json([
                'status' => 'error',
                'message' => 'An error occurred during SSO authentication.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Role default lokal untuk user baru hasil login SSO.
     * Role user lama tidak pernah diubah oleh login SSO.
     */
    protected function defaultRole(): ?Role
    {
        $name = config('services.sso.default_role');

        if (! is_string($name) || trim($name) === '') {
            return null;
        }

        $name = trim($name);

        return Role::whereRaw('LOWER(name) = ?', [strtolower($name)])->first()
            ?? Role::whereRaw('LOWER(display_name) = ?', [strtolower($name)])->first();
    }
}
