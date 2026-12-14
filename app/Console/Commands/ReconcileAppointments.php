<?php

namespace App\Console\Commands;

use App\Services\AppointmentService;
use Illuminate\Console\Command;

class ReconcileAppointments extends Command
{
    protected $signature = 'app:reconcile-appointments';
    protected $description = 'Confirm appointment payments the app never reported, and refund requests no therapist accepted in time';

    public function handle(AppointmentService $appointments)
    {
        $confirmed = $appointments->reconcileUnpaid();
        $refunded = $appointments->refundUnaccepted();

        $this->info("Recovered {$confirmed} payment(s), refunded {$refunded} unaccepted appointment(s).");
    }
}
