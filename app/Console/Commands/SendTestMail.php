<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendTestMail extends Command
{
    protected $signature = 'mail:test {email : Alamat tujuan pengujian}';

    protected $description = 'Kirim email uji untuk memverifikasi konfigurasi SMTP';

    public function handle(): int
    {
        $email = (string) $this->argument('email');

        try {
            Mail::raw(
                'Email uji dari '.config('app.name').'. Jika Anda menerima pesan ini, SMTP berfungsi.',
                fn ($message) => $message->to($email)->subject('Uji Konfigurasi Email')
            );
        } catch (Throwable $e) {
            $this->error('Gagal mengirim: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Email uji terkirim ke '.$email.'.');

        return self::SUCCESS;
    }
}
