<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        $user = DB::transaction(function () use ($validated, $request) {
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
                'role' => 'trader',
            ]);

            Wallet::firstOrCreate(
                ['user_id' => $user->id],
                ['balance_usdt' => 10000]
            );

            AuditLog::record(
                $user->id,
                'REGISTER',
                "Registrasi akun baru ({$user->email}) dengan role {$user->role} dan saldo awal 10000 USDT.",
                $request
            );

            return $user->load('wallet');
        });

        $token = $user->createToken($request->input('device_name', 'api-token'))->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Registrasi berhasil',
            'token' => $token,
            'user' => $user,
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        if (!$user || !Hash::check($credentials['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Email atau password salah',
            ], 401);
        }

        Wallet::firstOrCreate(
            ['user_id' => $user->id],
            ['balance_usdt' => 10000]
        );
        $user->load('wallet');

        $token = $user->createToken($request->input('device_name', 'flutter-token'))->plainTextToken;

        AuditLog::record(
            $user->id,
            'LOGIN',
            "User {$user->email} ({$user->role}) berhasil login.",
            $request
        );

        return response()->json([
            'success' => true,
            'message' => 'Login berhasil',
            'token' => $token,
            'user' => $user,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Logout berhasil',
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();

        Wallet::firstOrCreate(
            ['user_id' => $user->id],
            ['balance_usdt' => 10000]
        );
        $user->load('wallet');

        return response()->json([
            'success' => true,
            'user' => $user,
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::where('email', $email)->first();

        if (!$user) {
            return response()->json([
                'success' => true,
                'message' => 'Jika email terdaftar, kode verifikasi reset password telah dikirim.',
            ]);
        }

        $code = (string) random_int(100000, 999999);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            [
                'token' => Hash::make($code),
                'created_at' => now(),
            ]
        );

        Log::info("RESET PASSWORD CODE [{$user->email}] (Role: {$user->role}): {$code}");

        AuditLog::record(
            $user->id,
            'FORGOT_PASSWORD',
            "Permintaan reset password untuk {$user->email}.",
            $request
        );

        $mailer = (string) config('mail.default', 'log');
        $isSimulatedMailer = in_array($mailer, ['log', 'array'], true);

        if (!$isSimulatedMailer) {
            try {
                Mail::raw(
                    "Halo {$user->name},\n\nKode reset password YZ Cryptocurrency Anda adalah: {$code}\nKode ini berlaku selama 60 menit.\n\nAbaikan pesan ini jika Anda tidak merasa meminta reset password.",
                    static function ($message) use ($user): void {
                        $message->to($user->email)
                            ->subject('Kode Reset Password — YZ Cryptocurrency');
                    }
                );
            } catch (\Throwable) {
                // Jangan menggagalkan flow jika pengiriman SMTP gagal sementara
            }

            return response()->json([
                'success' => true,
                'message' => 'Kode verifikasi reset password telah dikirim ke email Anda.',
                'delivery' => 'email',
            ]);
        }

        $isDevSimulateRequested = strtolower((string) $request->header('X-Dev-Simulate', '')) === 'true'
            || $request->boolean('dev_simulate');
        $allowAdminCodeInResponse = config('app.debug') === true
            || (!app()->environment('production') && $isDevSimulateRequested);

        $response = [
            'success' => true,
            'message' => $user->isAdmin() && !$allowAdminCodeInResponse
                ? 'Permintaan reset password admin tercatat. Periksa storage/logs/laravel.log atau gunakan perintah artisan admin:reset-password di server.'
                : 'Mode simulasi aktif (SMTP belum dikonfigurasi): gunakan kode verifikasi di bawah untuk mengatur ulang password Anda.',
            'delivery' => 'simulation',
        ];

        if (!$user->isAdmin() || $allowAdminCodeInResponse) {
            $response['verification_code'] = $code;
            $response['reset_code'] = $code;
            $response['expires_in_minutes'] = 60;
        }

        return response()->json($response);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $email = strtolower(trim($validated['email']));
        $user = User::where('email', $email)->first();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Email atau kode verifikasi tidak valid.',
            ], 422);
        }

        $record = DB::table('password_reset_tokens')
            ->where('email', $user->email)
            ->first();

        $expireMinutes = (int) config('auth.passwords.users.expire', 60);
        $isExpired = !$record
            || !$record->created_at
            || now()->diffInMinutes(\Carbon\Carbon::parse($record->created_at), true) > $expireMinutes;

        if ($isExpired || !Hash::check(trim($validated['token']), (string) $record->token)) {
            return response()->json([
                'success' => false,
                'message' => 'Kode verifikasi tidak valid atau sudah kedaluwarsa.',
            ], 422);
        }

        DB::transaction(function () use ($user, $validated, $request): void {
            $user->password = $validated['password'];
            $user->setRememberToken(Str::random(60));
            $user->save();

            // Revoke existing Sanctum tokens so old compromised sessions cannot remain active.
            $user->tokens()->delete();

            DB::table('password_reset_tokens')->where('email', $user->email)->delete();

            AuditLog::record(
                $user->id,
                'RESET_PASSWORD',
                "Password akun {$user->email} berhasil diatur ulang.",
                $request
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diperbarui. Silakan masuk dengan password baru Anda.',
        ]);
    }
}