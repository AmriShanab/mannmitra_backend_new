<?php

namespace App\Console\Commands;

use App\Services\TicketService;
use Illuminate\Console\Command;

class RefundUnansweredTickets extends Command
{
    protected $signature = 'app:refund-unanswered-tickets';
    protected $description = 'Refund paid listener requests that no listener accepted in time';

    public function handle(TicketService $tickets): int
    {
        $this->info("Refunded {$tickets->refundUnanswered()} listener request(s).");

        return self::SUCCESS;
    }
}
