<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The ANAF OAuth tokens of an account. Tokens are stored encrypted with the
 * application key; they are never sent to the browser.
 */
class AnafConnection extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'connected_by',
        'access_token',
        'refresh_token',
        'expires_at',
        'last_synced_at',
        'last_error',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }
}
