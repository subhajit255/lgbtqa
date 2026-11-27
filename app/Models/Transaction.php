<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function getPurchaseResponseAttribute($value)
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : $value;
        }
        return $value;
    }

    public function setPurchaseResponseAttribute($value)
    {
        $this->attributes['purchase_response'] = is_array($value) ? json_encode($value) : $value;
    }

    public function getPaymentResponseAttribute($value)
    {
        $val = $value ?? ($this->attributes['purchase_response'] ?? null);
        if (is_string($val)) {
            $decoded = json_decode($val, true);
            return is_array($decoded) ? $decoded : $val;
        }
        return $val;
    }

    public function setPaymentResponseAttribute($value)
    {
        $this->attributes['purchase_response'] = is_array($value) ? json_encode($value) : $value;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
