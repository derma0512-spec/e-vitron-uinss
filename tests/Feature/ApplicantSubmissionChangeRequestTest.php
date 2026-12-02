<?php

namespace Tests\Feature;

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\SubmissionResource\Pages\ListSubmissions;
use App\Models\Setting;
use App\Models\Submission;
use App\Models\User;
use App\Models\Videotron;
use App\Notifications\AdminSubmissionChangedNotification;
use Filament\Facades\Filament;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class ApplicantSubmissionChangeRequestTest extends TestCase
{
    use RefreshDatabase;

    protected User $applicant;

    protected User $admin;

    protected Videotron $videotronFitk;

    protected Videotron $videotronRektorat;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Setting::clearCache();

        $this->applicant = User::factory()->create([
            'name' => 'Budi Pemohon',
            'email' => 'budi.pemohon@uinssc.ac.id',
            'role' => 'mahasiswa',
            'unit_or_prodi' => 'HMJ Informatika',
            'phone' => '081234567890',
        ]);

        $this->admin = User::factory()->create([
            'name' => 'Admin UPT TIK',
            'email' => 'admin.evitron@uinssc.ac.id',
            'role' => 'admin',
            'account_status' => 'approved',
        ]);

        $this->videotronFitk = Videotron::create([
            'name' => 'Videotron FITK',
            'location' => 'Gedung FITK',
            'resolution' => '1920x1080',
            'orientation' => 'landscape',
            'condition' => 'normal',
            'is_active' => true,
        ]);

        $this->videotronRektorat = Videotron::create([
            'name' => 'Videotron Rektorat',
            'location' => 'Gedung Rektorat',
            'resolution' => '1080x1920',
            'orientation' => 'portrait',
            'condition' => 'normal',
            'is_active' => true,
        ]);
    }

    public function test_applicant_can_update_content_on_live_approved_submission_and_notifies_admins_via_bell_and_email(): void
    {
        Setting::set('admin_notification_emails', 'upt.tik@uinssc.ac.id, admin.evitron@uinssc.ac.id', 'string', 'helpdesk');

        $submission = Submission::create([
            'ticket_code' => 'VTR-202612-0001',
            'user_id' => $this->applicant->id,
            'title' => 'Seminar Nasional AI 2026',
            'content_type' => 'video',
            'video_duration_seconds' => 30,
            'description' => 'Publikasi seminar nasional kampus.',
            'pic_name' => 'Budi Pemohon',
            'organization' => 'HMJ Informatika',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/materi-lama',
            'start_date' => now()->timezone('Asia/Jakarta')->subDay()->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'status' => 'disetujui',
            'material_downloaded_at' => now()->subHours(2),
            'material_downloaded_by' => $this->admin->id,
        ]);
        $submission->videotrons()->attach([$this->videotronFitk->id, $this->videotronRektorat->id]);

        Notification::fake();

        $response = $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => 'https://drive.google.com/drive/folders/materi-baru-pemateri',
            'start_date' => $submission->start_date->toDateString(),
            'end_date' => $submission->end_date->toDateString(),
            'change_reason' => 'Update video karena ada tambahan pemateri baru dari kementerian.',
        ]);

        $response->assertRedirect(route('pengajuan.index', ['status' => 'menunggu']));
        $response->assertSessionHas('success');

        $submission->refresh();
        $this->assertSame('menunggu', $submission->status);
        $this->assertSame('https://drive.google.com/drive/folders/materi-baru-pemateri', $submission->gdrive_link);
        $this->assertNull($submission->material_downloaded_at);
        $this->assertNull($submission->material_downloaded_by);
        $this->assertNotNull($submission->last_applicant_change_at);
        $this->assertTrue($submission->hasPendingApplicantChange());
        $this->assertStringContainsString('tambahan pemateri baru', (string) $submission->last_applicant_change_summary);

        $this->assertDatabaseHas('submission_status_histories', [
            'submission_id' => $submission->id,
            'user_id' => $this->applicant->id,
            'from_status' => 'disetujui',
            'to_status' => 'menunggu',
        ]);

        // Filament database bell notification sent to active admin
        Notification::assertSentTo($this->admin, DatabaseNotification::class);

        // On-demand email notification sent once per unique email (admin_notification_emails + active admin deduplicated)
        $sentEmails = [];
        Notification::assertSentOnDemand(
            AdminSubmissionChangedNotification::class,
            function (AdminSubmissionChangedNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$sentEmails, $submission): bool {
                $route = $notifiable->routes['mail'] ?? null;
                if (is_string($route)) {
                    $sentEmails[] = $route;
                }

                $mailMessage = $notification->toMail($notifiable);
                $rendered = (string) $mailMessage->render();

                return in_array('mail', $channels, true)
                    && $notification->submission->id === $submission->id
                    && str_contains($rendered, $submission->ticket_code)
                    && str_contains($rendered, 'tambahan pemateri baru');
            }
        );

        sort($sentEmails);
        $this->assertSame(['admin.evitron@uinssc.ac.id', 'upt.tik@uinssc.ac.id'], $sentEmails);
    }

    public function test_applicant_can_change_schedule_dates_and_upload_optional_new_pdf_surat(): void
    {
        $submission = Submission::create([
            'ticket_code' => 'VTR-202612-0002',
            'user_id' => $this->applicant->id,
            'title' => 'Dies Natalis Kampus',
            'content_type' => 'poster',
            'description' => 'Poster dies natalis.',
            'pic_name' => 'Budi Pemohon',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/file/d/poster-awal/view',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(4)->toDateString(),
            'status' => 'menunggu',
        ]);
        $submission->videotrons()->attach($this->videotronFitk->id);

        Notification::fake();

        $newStart = now()->timezone('Asia/Jakarta')->addDays(5)->toDateString();
        $newEnd = now()->timezone('Asia/Jakarta')->addDays(8)->toDateString();
        $fakePdf = UploadedFile::fake()->createWithContent(
            'surat-revisi-tanggal.pdf',
            "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"
        );

        $response = $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => $submission->gdrive_link,
            'start_date' => $newStart,
            'end_date' => $newEnd,
            'surat_peminjaman' => $fakePdf,
            'change_reason' => 'Acara diundur menyesuaikan jadwal pimpinan rektorat.',
        ]);

        $response->assertRedirect(route('pengajuan.index', ['status' => 'menunggu']));

        $submission->refresh();
        $this->assertSame($newStart, $submission->start_date?->toDateString());
        $this->assertSame($newEnd, $submission->end_date?->toDateString());
        $this->assertNotNull($submission->surat_peminjaman);
        Storage::disk('local')->assertExists($submission->surat_peminjaman);
        $this->assertStringContainsString('Jadwal tayang diubah', (string) $submission->last_applicant_change_summary);
        $this->assertStringContainsString('Surat Permohonan (PDF) baru', (string) $submission->last_applicant_change_summary);
    }

    public function test_applicant_can_report_updated_file_inside_same_google_drive_folder(): void
    {
        $submission = Submission::create([
            'ticket_code' => 'VTR-202612-0007',
            'user_id' => $this->applicant->id,
            'title' => 'Kuliah Umum Syariah',
            'content_type' => 'video',
            'video_duration_seconds' => 30,
            'description' => 'Kuliah umum fakultas syariah.',
            'pic_name' => 'Budi Pemohon',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/kuliah-umum-syariah',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(1)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(4)->toDateString(),
            'status' => 'disetujui',
            'material_downloaded_at' => now()->subHour(),
            'material_downloaded_by' => $this->admin->id,
        ]);
        $submission->videotrons()->attach([$this->videotronFitk->id, $this->videotronRektorat->id]);

        Notification::fake();

        $response = $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => $submission->gdrive_link,
            'content_updated_in_same_drive' => '1',
            'start_date' => $submission->start_date->toDateString(),
            'end_date' => $submission->end_date->toDateString(),
            'change_reason' => 'File video di dalam folder Drive yang sama sudah diganti dengan versi pemateri terbaru.',
        ]);

        $response->assertRedirect(route('pengajuan.index', ['status' => 'menunggu']));
        $response->assertSessionHas('success');

        $submission->refresh();
        $this->assertSame('menunggu', $submission->status);
        $this->assertSame('https://drive.google.com/drive/folders/kuliah-umum-syariah', $submission->gdrive_link);
        $this->assertNull($submission->material_downloaded_at);
        $this->assertStringContainsString('folder Google Drive yang sama', (string) $submission->last_applicant_change_summary);

        Notification::assertSentTo($this->admin, DatabaseNotification::class);
        Notification::assertSentOnDemand(AdminSubmissionChangedNotification::class);
    }

    public function test_change_request_rejects_no_op_submission_and_invalid_inputs(): void
    {
        Setting::set('max_display_days', 5, 'integer', 'policy');

        $submission = Submission::create([
            'ticket_code' => 'VTR-202612-0003',
            'user_id' => $this->applicant->id,
            'title' => 'Kuliah Umum',
            'content_type' => 'poster',
            'description' => 'Poster kuliah umum.',
            'pic_name' => 'Budi Pemohon',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/asli',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(4)->toDateString(),
            'status' => 'menunggu',
        ]);

        // 1. Tidak ada satu pun field yang diubah
        $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => 'https://drive.google.com/drive/folders/asli',
            'start_date' => $submission->start_date->toDateString(),
            'end_date' => $submission->end_date->toDateString(),
            'change_reason' => 'Mencoba kirim tanpa mengubah apapun.',
        ])->assertSessionHasErrors(['change_reason']);

        // 2. Link bukan Google Drive
        $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => 'https://example.com/bukan-drive',
            'start_date' => $submission->start_date->toDateString(),
            'end_date' => $submission->end_date->toDateString(),
            'change_reason' => 'Ganti link ke domain luar.',
        ])->assertSessionHasErrors(['gdrive_link']);

        // 3. Tanggal melebihi max_display_days (5 hari)
        $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => $submission->gdrive_link,
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(10)->toDateString(),
            'change_reason' => 'Perpanjang jadwal menjadi sembilan hari.',
        ])->assertSessionHasErrors(['end_date']);

        // 4. Tanggal mulai baru di masa lalu
        $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => $submission->gdrive_link,
            'start_date' => now()->timezone('Asia/Jakarta')->subDays(2)->toDateString(),
            'end_date' => $submission->end_date->toDateString(),
            'change_reason' => 'Mundurkan tanggal ke kemarin.',
        ])->assertSessionHasErrors(['start_date']);
    }

    public function test_other_user_or_finalized_submission_cannot_submit_change(): void
    {
        $otherUser = User::factory()->create(['role' => 'mahasiswa']);

        $finishedSubmission = Submission::create([
            'ticket_code' => 'VTR-202612-0004',
            'user_id' => $this->applicant->id,
            'title' => 'Agenda Selesai',
            'content_type' => 'poster',
            'description' => 'Sudah selesai.',
            'pic_name' => 'Budi Pemohon',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/selesai',
            'start_date' => now()->timezone('Asia/Jakarta')->subDays(5)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->subDays(2)->toDateString(),
            'status' => 'selesai',
        ]);

        // Orang lain mencoba mengubah tiket milik pemohon -> 404
        $this->actingAs($otherUser)->post(route('pengajuan.change', $finishedSubmission->ticket_code), [
            'gdrive_link' => 'https://drive.google.com/drive/folders/hacked',
            'change_reason' => 'Mencoba ubah tiket orang lain.',
        ])->assertNotFound();

        // Pemilik mencoba mengubah pengajuan yang sudah selesai -> ditolak
        $this->actingAs($this->applicant)->post(route('pengajuan.change', $finishedSubmission->ticket_code), [
            'gdrive_link' => 'https://drive.google.com/drive/folders/baru',
            'change_reason' => 'Ingin ubah padahal sudah selesai.',
        ])->assertSessionHas('error');

        $this->assertSame('selesai', $finishedSubmission->fresh()->status);
    }

    public function test_change_request_still_saves_and_records_bell_notification_when_email_transport_fails(): void
    {
        $submission = Submission::create([
            'ticket_code' => 'VTR-202612-0005',
            'user_id' => $this->applicant->id,
            'title' => 'Pengujian Ketahanan Email Admin',
            'content_type' => 'poster',
            'description' => 'Uji gagal kirim email.',
            'pic_name' => 'Budi Pemohon',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/awal-smtp',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(4)->toDateString(),
            'status' => 'disetujui',
        ]);

        Mail::shouldReceive('mailer')
            ->once()
            ->andThrow(new TransportException('Brevo API timeout'));
        Log::spy();

        $response = $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => 'https://drive.google.com/drive/folders/update-smtp',
            'change_reason' => 'Update poster terbaru meski email sedang gangguan.',
        ]);

        $response->assertRedirect(route('pengajuan.index', ['status' => 'menunggu']));
        $this->assertSame('menunggu', $submission->fresh()->status);
        $this->assertSame(
            1,
            $this->admin->notifications()->where('data->title', 'Perubahan Pengajuan oleh Pemohon')->count()
        );
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_admin_can_configure_notification_emails_and_sees_changed_badge_in_submissions_panel(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::getCurrentPanel()->boot();

        $this->actingAs($this->admin);

        // 1. Validasi email tidak valid ditolak
        Livewire::test(ManageSettings::class)
            ->set('admin_notification_emails', 'email-tidak-valid')
            ->call('save')
            ->assertHasErrors(['admin_notification_emails']);

        // 2. Email valid disimpan & dinormalisasi
        Livewire::test(ManageSettings::class)
            ->set('admin_notification_emails', 'UPT.TIK@uinssc.ac.id, operator@uinssc.ac.id, upt.tik@uinssc.ac.id')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified();

        $this->assertSame('upt.tik@uinssc.ac.id, operator@uinssc.ac.id', setting('admin_notification_emails'));

        // 3. Tabel & Drawer Admin menampilkan badge "Diubah Pemohon" & ringkasan perubahan
        $changedSubmission = Submission::create([
            'ticket_code' => 'VTR-202612-0006',
            'user_id' => $this->applicant->id,
            'title' => 'Konferensi Internasional',
            'content_type' => 'video',
            'video_duration_seconds' => 30,
            'description' => 'Konferensi internasional.',
            'pic_name' => 'Budi Pemohon',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/konferensi-v2',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(5)->toDateString(),
            'status' => 'menunggu',
            'last_applicant_change_at' => now(),
            'last_applicant_change_summary' => 'Tautan Google Drive materi diperbarui oleh pemohon. Alasan: Ada pemateri baru.',
        ]);
        $changedSubmission->videotrons()->attach($this->videotronFitk->id);

        Livewire::test(ListSubmissions::class)
            ->assertSee('Review Perubahan')
            ->call('selectSubmission', $changedSubmission->id)
            ->assertSee('Perubahan Konten / Jadwal dari Pemohon')
            ->assertSee('Ada pemateri baru.');
    }

    public function test_wizard_and_guide_display_multi_videotron_folder_and_filename_instructions(): void
    {
        $wizard = $this->actingAs($this->applicant)->get(route('pengajuan.create'));
        $wizard->assertOk();
        $wizard->assertSee('Panduan Multi-Videotron: Gunakan 1 Folder Google Drive');
        $wizard->assertSee('Contoh Penamaan File di Dalam Folder:');
        $wizard->assertSee('buildExampleFilename');

        $guide = $this->actingAs($this->applicant)->get(route('panduan'));
        $guide->assertOk();
        $guide->assertSee('Multi-Videotron (1 Folder &amp; Penamaan File)', false);
        $guide->assertSee('JudulKegiatan_Videotron-FITK.mp4');
    }
}
