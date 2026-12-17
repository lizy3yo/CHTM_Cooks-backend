<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /** Local/testing starting password of the base accounts. */
    private const LOCAL_PASSWORD = 'Password@123';

    /**
     * Seed the application's database.
     *
     * The base accounts are created once. A rerun refreshes their profile
     * fields but never their password, so a changed password is kept. In
     * production they are only created when SEED_ADMIN_PASSWORD is set; that
     * password is then their starting one and must be changed at first
     * sign-in.
     */
    public function run(): void
    {
        // 1. Superadmin
        $this->account('superadmin@gmail.com', [
            'role' => 'superadmin',
            'first_name' => 'Superadmin',
            'last_name' => 'User',
            'is_active' => true,
            'email_verified' => true,
        ]);

        // 2. Admin
        $this->account('admin@gmail.com', [
            'role' => 'admin',
            'first_name' => 'Admin',
            'last_name' => 'User',
            'is_active' => true,
            'email_verified' => true,
        ]);

        // 3. Custodian
        $this->account('custodian@gmail.com', [
            'role' => 'custodian',
            'first_name' => 'Custodian',
            'last_name' => 'User',
            'is_active' => true,
            'email_verified' => true,
        ]);

        // 4. Instructor
        $this->account('instructor@gmail.com', [
            'role' => 'instructor',
            'first_name' => 'Instructor',
            'last_name' => 'User',
            'is_active' => true,
            'email_verified' => true,
        ]);

        // 5. Student
        $this->account('202311564@gordoncollege.edu.ph', [
            'role' => 'student',
            'first_name' => 'Student',
            'last_name' => 'User',
            'is_active' => true,
            'email_verified' => true,
            'year_level' => '3rd Year',
            'block' => 'A',
            'agreed_to_terms' => true,
            'trust_score' => 100,
        ]);

        // 6. The college's real records (students, lab classes, deeds of donation)
        //    plus sample activity. Opt-in so production only gets it when
        //    SEED_REAL_DATA=true (SEED_DEMO_DATA is the older name of the flag).
        if (filter_var(env('SEED_REAL_DATA', env('SEED_DEMO_DATA', false)), FILTER_VALIDATE_BOOLEAN)) {
            $this->call(RealDataSeeder::class);
        }
    }

    /**
     * Refreshes an existing account's profile fields (never its password) or
     * creates it with the starting password.
     */
    private function account(string $email, array $fields): void
    {
        $user = User::where('email', $email)->first();
        if ($user) {
            $user->fill($fields)->save();
            return;
        }

        $seedPassword = (string) env('SEED_ADMIN_PASSWORD', '');
        $production = app()->isProduction();
        if ($production && $seedPassword === '') {
            $this->command?->warn("Skipped {$email}: set SEED_ADMIN_PASSWORD to create the base accounts in production.");
            return;
        }

        User::create($fields + [
            'email' => $email,
            'password' => Hash::make($seedPassword !== '' ? $seedPassword : self::LOCAL_PASSWORD),
            // A known starting password must be replaced at first sign-in.
            'must_change_password' => $production,
        ]);
    }
}
