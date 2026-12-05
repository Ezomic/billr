<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['workspace_id', 'name', 'email', 'phone', 'address', 'city', 'postal_code', 'country', 'vat_number', 'currency', 'payment_terms_days'])]
class Client extends Model
{
    use SoftDeletes;

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** @return HasMany<Project, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /** @return BelongsToMany<User, $this> */
    public function portalUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'client_user')->withTimestamps();
    }

    /** @return HasMany<Invitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    public static function hashPortalToken(string $token): string
    {
        return hash('sha256', $token);
    }

    // An unknown and an expired token both 404, so a probe cannot tell them apart.
    public static function findByPortalTokenOrFail(string $token): self
    {
        return self::query()
            ->where('portal_token', self::hashPortalToken($token))
            ->where('portal_token_expires_at', '>', now())
            ->firstOrFail();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'portal_token_expires_at' => 'datetime',
        ];
    }
}
