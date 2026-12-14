<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/** Stored in the notifications table: booked, accepted or cancelled. */
class AppointmentUpdate extends Notification
{
    public function __construct(
        private string $title,
        private string $body,
        private string $appointmentId,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'type' => 'appointment_update',
            'payload' => ['appointment_id' => $this->appointmentId],
        ];
    }
}
