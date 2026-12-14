<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Seeder;

class AdminSeeder extends Seeder
{
    /**
     * Seed the default Admin account for YZ Cryptocurrency.
     */
    public function run(): void
    {
        $admin = User::updateOrCreate(
            ['email' => 'admin@yzcrypto.com'],
            [
                'name' => 'Admin YZ Cryptocurrency',
                'password' => 'password123',
                'role' => 'admin',
                'email_verified_at' => now(),
            ]
        );

        Wallet::firstOrCreate(
            ['user_id' => $admin->id],
            ['balance_usdt' => 10000]
        );
    }
}
