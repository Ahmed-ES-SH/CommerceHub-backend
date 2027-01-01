<?php

namespace App\Domain\Identity\Models;

use App\Domain\Cart\Models\CartItem;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

/**
 * Any account. Roles are derived, never stored: customer = any user, vendor = owns a store,
 * admin = `is_platform_admin` (data-model.md §User).
 */
#[UseFactory(UserFactory::class)]
#[Fillable(['name', 'email', 'password', 'locale'])]
#[Hidden(['password'])]
class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Schema v5 has no `remember_token` column: the API authenticates with tokens only.
     *
     * @var string
     */
    protected $rememberTokenName = '';

    /**
     * Mirrors the column defaults, so a user created in this request reads them without a refresh.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_platform_admin' => false,
        'is_demo' => false,
        'is_sandbox' => false,
        'locale' => 'en',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_platform_admin' => 'boolean',
            'is_demo' => 'boolean',
            'demo_role' => DemoRole::class,
            'is_sandbox' => 'boolean',
        ];
    }

    /**
     * Emails are stored trimmed and lower-cased; the database CHECK rejects anything else.
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $email): string => Str::lower(trim($email)));
    }

    /**
     * @return HasOne<Store, $this>
     */
    public function store(): HasOne
    {
        return $this->hasOne(Store::class, 'owner_id');
    }

    /**
     * @return HasMany<CartItem, $this>
     */
    public function cartItems(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<UserAddress, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(UserAddress::class);
    }

    public function preferredLocale(): string
    {
        return $this->locale;
    }

    public function isVendor(): bool
    {
        return $this->store !== null;
    }

    public function isPlatformAdmin(): bool
    {
        return $this->is_platform_admin;
    }

    /**
     * One of the three demo logins while DEMO_ENABLED is off: it can't sign in or use its tokens.
     */
    public function isSwitchedOffDemoLogin(): bool
    {
        return $this->demo_role !== null && ! config('commerce.demo.enabled');
    }
}
