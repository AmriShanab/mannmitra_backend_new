<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Tickets extends Model
{
    use HasFactory;

    protected $fillable = [
        'ticket_id',
        'user_id',
        'listener_id',
        'subject',
        'status',
        'payment_verified',
        'razorpay_order_id',    // Add this
        'razorpay_payment_id',  // Add this
        'paid_at',
        'refund_id',
        'refunded_at',
    ];

    protected $casts = [
        'paid_at' => 'datetime',
        'refunded_at' => 'datetime',
    ];

    protected $guarded = [];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function listener()
    {
        return $this->belongsTo(User::class, 'listener_id');
    }

    public function messages()
    {
        return $this->hasMany(ListerMessages::class, 'ticket_id', 'ticket_id');
    }

    public function payment()
    {
        return $this->hasOne(Payments::class);
    }
}
