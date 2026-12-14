<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use Carbon\Carbon;
use Illuminate\Console\Command;

class ClosedExpiredAppointments extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'closed:expired:appointments';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $today = Carbon::today();
        
        // A paid request nobody accepted stays "pending" until it has been refunded.
        $appointments = Appointment::where('scheduled_at', '<', $today)
                                    ->where(fn ($q) => $q->where('status', 'confirmed')
                                        ->orWhere(fn ($p) => $p->where('status', 'pending')->whereNull('razorpay_payment_id')))
                                    ->update(['status' => 'closed']);

        // Bookings whose payment was never completed (abandoned checkout) free themselves up.
        $abandoned = Appointment::where('status', 'pending_payment')
                                    ->where('created_at', '<', now()->subHours(2))
                                    ->update(['status' => 'cancelled']);

        $this->info("Successfully expired {$appointments} old Appointments, cancelled {$abandoned} unpaid bookings");
    }
}
