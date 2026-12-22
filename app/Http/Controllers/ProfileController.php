<?php

namespace App\Http\Controllers;

use App\Services\SsoPasswordService;
use Illuminate\Http\Request;

/**
 * Profil pengguna + ubah password terpusat lewat main-sso (K2).
 *
 * Identitas (nama, NIK, username, email, unit) bersumber dari SSO dan hanya
 * bisa dibaca di sini. Perubahan password diteruskan ke SSO; client tidak
 * pernah meng-hash password sendiri.
 */
class ProfileController extends Controller
{
    public function __construct(protected SsoPasswordService $passwords)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user()->loadMissing(['role', 'organizationUnit']);

        return view('profile.index', compact('user'));
    }

    public function updatePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'current_password.required' => 'Password lama wajib diisi.',
            'password.required' => 'Password baru wajib diisi.',
            'password.min' => 'Password baru minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi password baru tidak sama.',
        ]);

        $result = $this->passwords->change(
            $request->user(),
            $data['current_password'],
            $data['password'],
        );

        if (! $result['ok']) {
            $errors = $result['errors'] ?? [];
            if (empty($errors)) {
                $errors = ['password' => [$result['message'] ?? 'Gagal mengubah password.']];
            }

            return back()->withErrors($errors)->withInput($request->only('current_password'));
        }

        return back()->with('success', $result['message'] ?? 'Password berhasil diubah.');
    }
}
