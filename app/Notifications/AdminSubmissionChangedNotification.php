<?php

namespace App\Notifications;

use App\Models\Submission;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class AdminSubmissionChangedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Buat instance notifikasi email admin untuk perubahan pengajuan oleh pemohon.
     *
     * @param  array<int, string>  $changeDetails
     */
    public function __construct(
        public Submission $submission,
        public string $changeReason,
        public array $changeDetails,
        public string $previousStatusLabel
    ) {
        $this->afterCommit();
    }

    /**
     * Kanal pengiriman email notifikasi untuk admin.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Representasi email notifikasi perubahan pengajuan ke admin.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $subject = sprintf(
            '[E-VITRON] Perubahan Pemohon - %s (#%s)',
            Str::limit($this->submission->title, 40),
            $this->submission->ticket_code
        );

        $adminUrl = route('filament.admin.resources.submissions.index', [
            'selected' => $this->submission->id,
            'from' => 'notification',
        ]);

        return (new MailMessage)
            ->subject($subject)
            ->view('emails.admin-submission-changed', [
                'subjectTitle' => $subject,
                'submission' => $this->submission,
                'changeReason' => $this->changeReason,
                'changeDetails' => $this->changeDetails,
                'previousStatusLabel' => $this->previousStatusLabel,
                'adminUrl' => $adminUrl,
            ]);
    }
}
