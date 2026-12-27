<?php

namespace App\Domain\Identity\Models;

use App\Domain\Business\Models\Business;
use App\Domain\Business\Models\BusinessMember;
use App\Domain\Identity\Notifications\QueuedResetPassword;
use App\Domain\Identity\Notifications\QueuedVerifyEmail;
use App\Domain\Identity\Services\TrustedDeviceService;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUlids, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'region',
        'password',
        'avatar_url',
    ];

    protected $attributes = [
        'two_factor_enabled' => false,
        'is_platform_admin' => false,
    ];

    protected $hidden = [
        'password',
        'remember_token', 'session_version',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_enabled' => 'boolean',
            'is_platform_admin' => 'boolean',
        ];
    }

    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    public static function reservedEmail(?string $email): bool
    {
        $domain = strtolower(rtrim((string) strrchr((string) $email, '@'), '.'));

        return $domain === '@nguzo.co.tz' || str_ends_with($domain, '.nguzo.co.tz');
    }

    public function revokeAccess(): void
    {
        $this->increment('session_version');
        $this->tokens()->delete();
        OtpCode::where('user_id', $this->getKey())->active()->update(['consumed_at' => now()]);
        app(TrustedDeviceService::class)->revokeAll($this);
    }

    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(BusinessMember::class);
    }

    public function businesses(): BelongsToMany
    {
        return $this->belongsToMany(Business::class, 'business_members')
            ->withPivot(['role', 'status', 'job_title'])
            ->withTimestamps();
    }

    public function membershipIn(Business $business): ?BusinessMember
    {
        return $this->memberships()->where('business_id', $business->getKey())->first();
    }

    public function hasPassword(): bool
    {
        return $this->password !== null;
    }

    public function hasVerifiedPhone(): bool
    {
        return $this->phone !== null && $this->phone_verified_at !== null;
    }

    /** How many ways the user can still sign in. Used to stop them locking themselves out. */
    public function signInMethodCount(): int
    {
        return ($this->hasPassword() && $this->email ? 1 : 0)
            + ($this->hasVerifiedPhone() ? 1 : 0)
            + $this->socialAccounts()->count();
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new QueuedVerifyEmail);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new QueuedResetPassword($token));
    }

    // MustVerifyEmail: users without an email (SMS or GitHub sign-up) have nothing to verify.
    public function hasVerifiedEmail(): bool
    {
        return $this->email === null || $this->email_verified_at !== null;
    }
}
