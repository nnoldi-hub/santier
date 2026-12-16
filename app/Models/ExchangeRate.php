<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A BNR reference rate: lei for one unit of the currency, on one day.
 * The same for every account.
 */
class ExchangeRate extends Model
{
    protected $fillable = ['currency', 'rate_date', 'rate'];

    protected function casts(): array
    {
        return [
            'rate_date' => 'date:Y-m-d',
            'rate' => 'decimal:4',
        ];
    }
}
