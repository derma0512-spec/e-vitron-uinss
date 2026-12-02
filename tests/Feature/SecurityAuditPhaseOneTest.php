<?php

namespace Tests\Feature;

use App\Filament\Pages\HistoryAndRecap;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\SubmissionResource\Pages\ListSubmissions;
use App\Filament\Widgets\SubmissionTrendChartWidget;
use App\Filament\Widgets\UpcomingBroadcastsWidget;
use App\Filament\Widgets\VideotronUsageChartWidget;
use App\Http\Middleware\FilamentAuthenticate;
use App\Models\Setting;
use App\Models\Submission;
use App\Models\User;
use App\Models\Videotron;
use App\Notifications\AdminSubmissionChangedNotification;
use App\Services\BridgeSSOService;
use App\Services\SubmissionDecisionService;
use App\Services\VideotronPlaybackService;
use DomainException;
use Filament\Facades\Filament;
use Filament\Http\Middleware\AuthenticateSession;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class SecurityAuditPhaseOneTest extends TestCase
{
    use RefreshDatabase;

    protected User $activeAdmin;

    protected User $inactiveAdmin;

    protected User $applicant;

    protected Videotron $videotron;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Setting::clearCache();

        $this->activeAdmin = User::factory()->create([
            'name' => 'Admin Aktif',
            'email' => 'admin.aktif@uinssc.ac.id',
            'role' => 'admin',
            'account_status' => 'approved',
        ]);

        $this->inactiveAdmin = User::factory()->create([
            'name' => 'Admin Nonaktif',
            'email' => 'admin.nonaktif@uinssc.ac.id',
            'role' => 'admin',
            'account_status' => 'inactive',
        ]);

        $this->applicant = User::factory()->create([
            'name' => 'Mahasiswa Uji',
            'email' => 'mhs.uji@uinssc.ac.id',
            'identifier' => '2208109999',
            'role' => 'mahasiswa',
            'account_status' => 'approved',
        ]);

        $this->videotron = Videotron::create([
            'name' => 'Videotron FITK',
            'location' => 'Gedung FITK',
            'resolution' => '1920x1080',
            'orientation' => 'landscape',
            'condition' => 'normal',
            'is_active' => true,
        ]);
    }

    public function test_c01_filament_registers_persistent_auth_middleware_and_blocks_inactive_admin_livewire_actions(): void
    {
        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);
        $panel->boot();

        $persistentMiddleware = Livewire::getPersistentMiddleware();
        $this->assertContains(FilamentAuthenticate::class, $persistentMiddleware);
        $this->assertContains(AuthenticateSession::class, $persistentMiddleware);

        $submission = $this->createSubmission(['status' => 'menunggu']);

        $this->actingAs($this->inactiveAdmin);

        Livewire::test(ManageSettings::class)
            ->call('save')
            ->assertForbidden();

        Livewire::test(ListSubmissions::class)
            ->set('selectedSubmissionId', $submission->id)
            ->call('confirmApprove')
            ->assertForbidden();

        Livewire::test(HistoryAndRecap::class)
            ->call('exportPdf')
            ->assertForbidden();

        Livewire::test(HistoryAndRecap::class)
            ->call('exportCsv')
            ->assertForbidden();

        Livewire::test(HistoryAndRecap::class)
            ->call('markSubmissionTakenDown', $submission->id)
            ->assertForbidden();
    }

    public function test_h01_gdrive_link_rejects_quote_breakout_and_widget_renders_safe_anchor(): void
    {
        $fakePdf = UploadedFile::fake()->createWithContent(
            'surat.pdf',
            "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"
        );

        $this->actingAs($this->applicant)->post(route('pengajuan.store'), [
            'videotrons' => [$this->videotron->id],
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(1)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'title' => 'Uji Validasi Link',
            'content_type' => 'poster',
            'description' => 'Deskripsi uji.',
            'pic_name' => 'Mahasiswa Uji',
            'whatsapp' => '081234567890',
            'gdrive_link' => "https://drive.google.com/file/d/abc'test/view",
            'surat_peminjaman' => $fakePdf,
        ])->assertSessionHasErrors(['gdrive_link']);

        $this->assertNull(Submission::sanitizeGdriveUrl("https://drive.google.com/file/d/abc'test/view"));
        $this->assertNull(Submission::sanitizeGdriveUrl('http://drive.google.com/drive/folders/insecure'));
        $this->assertNull(Submission::sanitizeGdriveUrl('javascript:void(0)'));
        $this->assertSame(
            'https://drive.google.com/drive/folders/valid-123',
            Submission::sanitizeGdriveUrl('https://drive.google.com/drive/folders/valid-123')
        );

        $approved = $this->createSubmission([
            'status' => 'disetujui',
            'gdrive_link' => 'https://drive.google.com/drive/folders/valid-123',
            'start_date' => now()->timezone('Asia/Jakarta')->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::getCurrentPanel()->boot();
        $this->actingAs($this->activeAdmin);

        Livewire::test(UpcomingBroadcastsWidget::class)
            ->assertSee('href="https://drive.google.com/drive/folders/valid-123"', false)
            ->assertDontSee("window.open('https://drive.google.com", false);

        // Corrupt DB value directly to verify safe_gdrive_url fallback suppresses unsafe links
        $approved->forceFill(['gdrive_link' => 'javascript:void(0)'])->save();
        $this->assertNull($approved->fresh()->safe_gdrive_url);
    }

    public function test_h02_submit_revision_rejects_prohibited_fields_for_single_type_revisions(): void
    {
        // 1. Revisi surat saja tidak boleh menerima/menimpa gdrive_link
        $suratOnly = $this->createSubmission([
            'ticket_code' => 'VTR-202612-9001',
            'status' => 'revisi',
            'gdrive_link' => 'https://drive.google.com/drive/folders/original-safe',
        ]);
        $suratOnly->revisions()->create([
            'revision_type' => 'surat',
            'admin_feedback' => 'Mohon perbaiki stempel pada surat permohonan.',
            'previous_gdrive_link' => $suratOnly->gdrive_link,
            'requested_at' => now(),
        ]);

        $validPdf = UploadedFile::fake()->createWithContent(
            'surat-baru.pdf',
            "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"
        );

        $this->actingAs($this->applicant)->post(route('pengajuan.revision', $suratOnly->ticket_code), [
            'user_reply' => 'Surat sudah saya perbaiki.',
            'surat_peminjaman' => $validPdf,
            'gdrive_link' => 'javascript:void(0)',
        ])->assertSessionHasErrors(['gdrive_link']);

        $this->assertSame('https://drive.google.com/drive/folders/original-safe', $suratOnly->fresh()->gdrive_link);

        // 2. Revisi materi saja tidak boleh menerima/menyimpan file surat_peminjaman bebas
        $materiOnly = $this->createSubmission([
            'ticket_code' => 'VTR-202612-9002',
            'status' => 'revisi',
            'surat_peminjaman' => 'surat_peminjaman/original.pdf',
        ]);
        $materiOnly->revisions()->create([
            'revision_type' => 'materi',
            'admin_feedback' => 'Mohon perbaiki akses link Google Drive.',
            'previous_gdrive_link' => $materiOnly->gdrive_link,
            'requested_at' => now(),
        ]);

        $nonPdfUpload = UploadedFile::fake()->createWithContent('payload.txt', 'not a pdf file');

        $this->actingAs($this->applicant)->post(route('pengajuan.revision', $materiOnly->ticket_code), [
            'user_reply' => 'Akses Drive sudah saya buka.',
            'gdrive_link' => 'https://drive.google.com/drive/folders/updated-materi',
            'surat_peminjaman' => $nonPdfUpload,
        ])->assertSessionHasErrors(['surat_peminjaman']);

        $this->assertSame('surat_peminjaman/original.pdf', $materiOnly->fresh()->surat_peminjaman);
    }

    public function test_h04_submit_change_enforces_cooldown_and_notification_is_queueable(): void
    {
        $this->assertTrue(is_subclass_of(AdminSubmissionChangedNotification::class, ShouldQueue::class));

        $submission = $this->createSubmission([
            'ticket_code' => 'VTR-202612-9003',
            'status' => 'menunggu',
        ]);

        Notification::fake();

        // Perubahan pertama sukses
        $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => $submission->gdrive_link,
            'content_updated_in_same_drive' => '1',
            'change_reason' => 'Memperbarui file materi pada folder Drive yang sama.',
        ])->assertRedirect(route('pengajuan.index', ['status' => 'menunggu']));

        Notification::assertSentOnDemandTimes(AdminSubmissionChangedNotification::class, 1);

        // Perubahan kedua langsung setelahnya ditolak karena cooldown 10 menit
        $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => $submission->gdrive_link,
            'content_updated_in_same_drive' => '1',
            'change_reason' => 'Mencoba kirim berulang dalam jeda cooldown.',
        ])->assertSessionHas('error');

        // Jumlah notifikasi email tidak bertambah
        Notification::assertSentOnDemandTimes(AdminSubmissionChangedNotification::class, 1);
    }

    public function test_h05_approve_rejects_stale_drawer_version_and_cancelled_submission(): void
    {
        $submission = $this->createSubmission([
            'ticket_code' => 'VTR-202612-9004',
            'status' => 'menunggu',
        ]);
        Submission::whereKey($submission->id)->update([
            'updated_at' => now()->subMinute(),
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::getCurrentPanel()->boot();
        $this->actingAs($this->activeAdmin);

        $component = Livewire::test(ListSubmissions::class)
            ->call('selectSubmission', $submission->id);

        // Simulasikan pemohon mengganti link tepat sebelum admin menekan Setujui
        Submission::whereKey($submission->id)->update([
            'gdrive_link' => 'https://drive.google.com/drive/folders/bait-and-switch',
            'updated_at' => now(),
        ]);

        $component->call('confirmApprove')
            ->assertNotified('Persetujuan Gagal');

        $this->assertSame('menunggu', $submission->fresh()->status);

        // Pengajuan dibatalkan tidak dapat disetujui oleh service
        $submission->update(['status' => 'dibatalkan']);
        $this->expectException(DomainException::class);
        app(SubmissionDecisionService::class)->approve($submission->fresh());
    }

    public function test_h06_inactive_admin_and_deactivated_applicant_are_blocked_across_routes_and_sso(): void
    {
        $submission = $this->createSubmission([
            'ticket_code' => 'VTR-202612-9005',
            'status' => 'disetujui',
            'start_date' => now()->timezone('Asia/Jakarta')->subDays(5)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->subDay()->toDateString(),
            'surat_peminjaman' => 'surat_peminjaman/test.pdf',
        ]);
        Storage::disk('local')->put('surat_peminjaman/test.pdf', '%PDF-1.4 test');

        // 1. Admin nonaktif tidak boleh mendapat redirect bocoran ID tiket dari EnsureApplicantRole
        $response = $this->actingAs($this->inactiveAdmin)->get(route('pengajuan.show', $submission->ticket_code));
        $response->assertRedirect(route('login'));
        $this->assertGuest();

        // 2. Admin nonaktif tidak boleh melihat chart widgets atau menandai penurunan konten
        $this->actingAs($this->inactiveAdmin);
        $this->assertFalse(SubmissionTrendChartWidget::canView());
        $this->assertFalse(VideotronUsageChartWidget::canView());

        try {
            app(VideotronPlaybackService::class)->markAllVideotronsTakenDown($submission, $this->inactiveAdmin);
            $this->fail('Admin nonaktif seharusnya ditolak oleh VideotronPlaybackService.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('admin aktif', strtolower($e->getMessage()));
        }

        // 3. Pengaju yang dinonaktifkan ditolak di rute bersama (/, /informasi, /surat)
        $this->applicant->update(['account_status' => 'inactive']);

        $this->actingAs($this->applicant)->get(route('home'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($this->applicant)->get(route('panduan'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->actingAs($this->applicant)->get(route('pengajuan.surat', $submission->ticket_code))->assertRedirect(route('login'));
        $this->assertGuest();

        // 4. Pengaju yang dinonaktifkan juga ditolak saat mencoba login ulang lewat Bridge SSO
        $mockSso = Mockery::mock(BridgeSSOService::class);
        $mockSso->shouldReceive('isEnabled')->once()->andReturn(true);
        $mockSso->shouldReceive('login')->once()->with($this->applicant->identifier, 'password123')->andReturn([
            'success' => true,
            'status' => 'authenticated',
            'message' => 'OK',
            'token' => 'fake-sso-token',
        ]);
        $mockSso->shouldReceive('getProfile')->once()->andReturn(['success' => true, 'data' => []]);
        $mockSso->shouldReceive('parseProfileData')->once()->andReturn([
            'name' => $this->applicant->name,
            'email' => $this->applicant->email,
            'role' => 'mahasiswa',
            'unit_or_prodi' => 'Informatika',
            'avatar_url' => null,
            'phone' => null,
        ]);
        $this->app->instance(BridgeSSOService::class, $mockSso);

        $this->post(route('login.post'), [
            'identifier' => $this->applicant->identifier,
            'password' => 'password123',
        ])->assertSessionHas('error');

        $this->assertGuest();
    }

    public function test_h07_min_days_before_is_enforced_server_side_and_production_disables_simulate(): void
    {
        Setting::set('min_days_before_enabled', true, 'boolean', 'policy');
        Setting::set('min_days_before', 3, 'integer', 'policy');

        $fakePdf = UploadedFile::fake()->createWithContent(
            'surat-hx.pdf',
            "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"
        );

        // Pengajuan baru untuk hari ini ditolak saat H-3 aktif
        $this->actingAs($this->applicant)->post(route('pengajuan.store'), [
            'videotrons' => [$this->videotron->id],
            'start_date' => now()->timezone('Asia/Jakarta')->addDay()->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'title' => 'Pengajuan Mendadak',
            'content_type' => 'poster',
            'description' => 'Harusnya ditolak karena kurang dari H-3.',
            'pic_name' => 'Mahasiswa Uji',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/mendadak',
            'surat_peminjaman' => $fakePdf,
        ])->assertSessionHasErrors(['start_date']);

        // Pengajuan perubahan tanggal ke H+1 juga ditolak saat H-3 aktif
        $submission = $this->createSubmission([
            'ticket_code' => 'VTR-202612-9006',
            'status' => 'menunggu',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(5)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(6)->toDateString(),
        ]);

        $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'gdrive_link' => $submission->gdrive_link,
            'start_date' => now()->timezone('Asia/Jakarta')->addDay()->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(6)->toDateString(),
            'change_reason' => 'Memajukan jadwal lebih awal dari batas H-3.',
        ])->assertSessionHasErrors(['start_date']);

        // BridgeSSOService tidak boleh aktif dalam mode simulasi di environment production
        config(['services.bridge_sso.simulate' => true]);
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $service = new BridgeSSOService;
            $this->assertFalse($service->isSimulated());
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createSubmission(array $overrides = []): Submission
    {
        $submission = Submission::create(array_merge([
            'ticket_code' => 'VTR-202612-'.random_int(1000, 8999),
            'user_id' => $this->applicant->id,
            'title' => 'Kegiatan Kampus',
            'content_type' => 'poster',
            'description' => 'Deskripsi kegiatan.',
            'pic_name' => 'Mahasiswa Uji',
            'organization' => 'BEM Kampus',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/materi-default',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(4)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(6)->toDateString(),
            'status' => 'menunggu',
        ], $overrides));

        $submission->videotrons()->attach($this->videotron->id);

        return $submission;
    }
}
