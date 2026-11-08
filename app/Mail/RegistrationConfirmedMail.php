<?php

namespace App\Mail;

use App\Models\ActivityLog;
use App\Models\Participant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class RegistrationConfirmedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly Participant $participant)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Pendaftaran Running Event Berhasil Dikonfirmasi',
        );
    }

    public function content(): Content
    {
        $this->participant->loadMissing(['raceCategory', 'event']);

        return new Content(
            markdown: 'emails.registration-confirmed',
            with: ['participant' => $this->participant],
        );
    }

    public function failed(Throwable $e): void
    {
        Log::error('Pengiriman email konfirmasi gagal di antrean.', [
            'registration_code' => $this->participant->registration_code,
            'email' => $this->participant->email,
            'error' => $e->getMessage(),
        ]);

        ActivityLog::record(
            action: 'email_failed',
            subject: $this->participant,
            adminId: null,
            description: 'Gagal mengirim email konfirmasi via antrean: '.$e->getMessage(),
        );
    }
}
