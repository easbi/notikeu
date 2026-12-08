<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class KgbVerificationNotification extends Notification
{
    private $kgbId;
    private $nama;
    private $nip;
    private $stage;
    private $message;

    public function __construct(int $kgbId, string $nama, string $nip, ?string $stage, string $message)
    {
        $this->kgbId = $kgbId;
        $this->nama = $nama;
        $this->nip = $nip;
        $this->stage = $stage;
        $this->message = $message;
    }

    public function via($notifiable)
    {
        return ['database'];
    }

    public function toDatabase($notifiable)
    {
        return [
            'kgb_id' => $this->kgbId,
            'nama' => $this->nama,
            'nip' => $this->nip,
            'tahap_verifikasi' => $this->stage,
            'message' => $this->message,
            'url' => route('kgb.show', $this->kgbId),
        ];
    }
}
