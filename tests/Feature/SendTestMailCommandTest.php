<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SendTestMailCommandTest extends TestCase
{
    public function test_mail_test_command_sends_raw_mail(): void
    {
        Mail::fake();

        $this->artisan('mail:test', ['email' => 'runner@example.com'])
            ->expectsOutputToContain('Email uji terkirim ke runner@example.com.')
            ->assertSuccessful();
    }

    public function test_mail_test_command_handles_failure(): void
    {
        Mail::shouldReceive('raw')
            ->once()
            ->andThrow(new \RuntimeException('SMTP connect() failed'));

        $this->artisan('mail:test', ['email' => 'runner@example.com'])
            ->expectsOutputToContain('Gagal mengirim: SMTP connect() failed')
            ->assertFailed();
    }

    public function test_message_sent_event_listener_logs_recipients(): void
    {
        Log::spy();
        config(['mail.default' => 'array']);

        Mail::raw('Test body', function ($message) {
            $message->to('runner@example.com')->subject('Testing');
        });

        Log::shouldHaveReceived('info')->withArgs(function ($message, $context) {
            return $message === 'Email terkirim.'
                && ($context['to'] ?? null) === ['runner@example.com']
                && ($context['subject'] ?? null) === 'Testing';
        });
    }
}
