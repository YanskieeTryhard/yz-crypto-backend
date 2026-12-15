<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AdminResetPasswordCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'admin:reset-password
                            {email : Email akun yang password-nya akan direset}
                            {new_password : Password baru (minimal 8 karakter)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Reset password akun admin atau user langsung melalui CLI/SSH server';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $newPassword = (string) $this->argument('new_password');

        if (strlen($newPassword) < 8) {
            $this->error('Password baru minimal harus 8 karakter.');

            return self::FAILURE;
        }

        $user = User::where('email', $email)->first();

        if (!$user) {
            $this->error("User dengan email '{$email}' tidak ditemukan.");

            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $newPassword): void {
            $user->password = $newPassword;
            $user->setRememberToken(Str::random(60));
            $user->save();

            $user->tokens()->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();

            AuditLog::record(
                $user->id,
                'ADMIN_CLI_RESET_PASSWORD',
                "Password akun {$user->email} (Role: {$user->role}) direset melalui artisan CLI."
            );
        });

        Log::info("ADMIN CLI RESET PASSWORD [{$user->email}] (Role: {$user->role}) berhasil dijalankan.");

        $this->info("Password untuk {$user->email} (Role: {$user->role}) berhasil direset.");

        return self::SUCCESS;
    }
}
