<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The base staff accounts (DatabaseSeeder). These are sign-in names, not
     * inboxes of ours: a stranger may own them. So they are never emailed
     * (AppServiceProvider), can't reset a password by email, and skip
     * two-factor sign-in.
     */
    public const BASE_STAFF_EMAILS = [
        'superadmin@gmail.com',
        'admin@gmail.com',
        'custodian@gmail.com',
        'instructor@gmail.com',
    ];

    public static function isBaseStaffEmail(string $email): bool
    {
        return in_array(strtolower(trim($email)), self::BASE_STAFF_EMAILS, true);
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'email',
        'password',
        'role',
        'first_name',
        'last_name',
        'profile_photo_url',
        'profile_photo_public_id',
        'is_active',
        'last_login',
        'email_verified',
        'email_verification_token',
        'email_verification_expires',
        'password_reset_token',
        'password_reset_expires',
        'year_level',
        'block',
        'agreed_to_terms',
        'trust_score',
        'onboarding_completed_at',
        'student_number',
        'middle_name',
        'name_suffix',
        'program',
        'enrollment_status',
        'must_change_password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'email_verified' => 'boolean',
            'agreed_to_terms' => 'boolean',
            'trust_score' => 'integer',
            'must_change_password' => 'boolean',
            'onboarding_completed_at' => 'datetime',
            'last_login' => 'datetime',
            'email_verification_expires' => 'datetime',
            'password_reset_expires' => 'datetime',
        ];
    }

    /**
     * Classes enrolled in (if user is student)
     */
    public function enrolledClasses()
    {
        return $table = $this->belongsToMany(ClassCode::class, 'class_code_student', 'user_id', 'class_code_id');
    }

    /**
     * Classes instructing (if user is instructor)
     */
    public function instructingClasses()
    {
        return $this->belongsToMany(ClassCode::class, 'class_code_instructor', 'user_id', 'class_code_id');
    }

    /**
     * Serve profile photos through Cloudinary delivery transformations: automatic
     * modern format (WebP/AVIF) and quality, capped at 400px wide (the largest
     * avatar in the UI is 192 CSS px, so this covers 2x screens). The stored
     * original is untouched. Non-Cloudinary URLs and URLs that already carry a
     * transformation are returned as-is, so the accessor is idempotent.
     */
    protected function profilePhotoUrl(): Attribute
    {
        return Attribute::get(fn (?string $value) => $value === null
            ? null
            : preg_replace(
                '#^(https://res\.cloudinary\.com/[^/]+/image/upload/)(v\d+/)#',
                '$1f_auto,q_auto,c_limit,w_400/$2',
                $value,
                1
            ));
    }
}
