<?php

namespace Tests\Feature;

use App\Filament\Pages\HistoryAndRecap;
use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\SubmissionResource\Pages\ListSubmissions;
use App\Http\Middleware\PreventBackHistory;
use App\Models\Setting;
use App\Models\Submission;
use App\Models\User;
use App\Models\Videotron;
use App\Services\BridgeSSOService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class SecurityAuditPhaseTwoTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $applicant;

    protected Videotron $videotron;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Setting::clearCache();

        $this->admin = User::factory()->create([
            'name' => 'Admin Uji',
            'email' => 'admin.p2@uinssc.ac.id',
            'role' => 'admin',
            'account_status' => 'approved',
        ]);

        $this->applicant = User::factory()->create([
            'name' => 'Pemohon Uji',
            'email' => 'pemohon.p2@uinssc.ac.id',
            'role' => 'mahasiswa',
            'account_status' => 'approved',
        ]);

        $this->videotron = Videotron::create([
            'name' => 'Videotron Rektorat',
            'location' => 'Gedung Rektorat',
            'resolution' => '1920x1080',
            'orientation' => 'landscape',
            'condition' => 'normal',
            'is_active' => true,
        ]);
    }

    public function test_m01_admin_per_page_is_clamped_and_export_limits_are_bounded(): void
    {
        $this->assertSame(500, HistoryAndRecap::MAX_PDF_EXPORT_ROWS);
        $this->assertSame(5000, HistoryAndRecap::MAX_CSV_EXPORT_ROWS);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::getCurrentPanel()->boot();
        $this->actingAs($this->admin);

        Livewire::test(ListSubmissions::class)
            ->set('perPage', 99999)
            ->assertSet('perPage', 10);

        Livewire::test(HistoryAndRecap::class)
            ->set('perPage', 99999)
            ->assertSet('perPage', 10);
    }

    public function test_m02_template_doc_url_rejects_unsafe_schemes_and_falls_back_safely(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::getCurrentPanel()->boot();
        $this->actingAs($this->admin);

        foreach (['javascript:void(0)', 'data:text/html,test', '//evil.example/file.docx'] as $badUrl) {
            Livewire::test(ManageSettings::class)
                ->set('template_doc_url', $badUrl)
                ->call('save')
                ->assertHasErrors(['template_doc_url']);
        }

        Livewire::test(ManageSettings::class)
            ->set('template_doc_url', '/downloads/Template-Surat-Permohonan-Videotron-UINSSC.docx')
            ->call('save')
            ->assertHasNoErrors();

        Livewire::test(ManageSettings::class)
            ->set('template_doc_url', 'https://docs.google.com/document/d/template-resmi')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('https://docs.google.com/document/d/template-resmi', Setting::get('template_doc_url'));

        // Corrupt DB value directly to verify safe fallback in Setting::get()
        Setting::where('key', 'template_doc_url')->update(['value' => 'javascript:void(0)']);
        Setting::clearCache();

        $this->assertSame(Setting::DEFAULT_TEMPLATE_DOC_URL, Setting::get('template_doc_url'));
    }

    public function test_m03_login_old_identifier_safely_encodes_quotes_in_alpine_xdata(): void
    {
        $response = $this->withSession([
            '_old_input' => [
                'identifier' => "user'quote\"test",
            ],
        ])->get(route('login'));

        $response->assertOk();
        $response->assertDontSee("identifier: 'user&#039;quote", false);
        $response->assertSee("identifier: 'user\\u0027quote\\u0022test'", false);
    }

    public function test_m04_admin_panel_registers_prevent_back_history_middleware(): void
    {
        $panel = Filament::getPanel('admin');
        $this->assertContains(PreventBackHistory::class, $panel->getMiddleware());

        $response = $this->actingAs($this->admin)->get('/admin');
        $response->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_m05_input_lengths_malformed_dates_and_old_pdf_cleanup_work_safely(): void
    {
        $fakePdf = UploadedFile::fake()->createWithContent(
            'surat.pdf',
            "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"
        );

        // 1. description > 2000 karakter ditolak
        $this->actingAs($this->applicant)->post(route('pengajuan.store'), [
            'videotrons' => [$this->videotron->id],
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(1)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'title' => 'Uji Panjang Deskripsi',
            'content_type' => 'poster',
            'description' => str_repeat('A', 2005),
            'pic_name' => 'Pemohon Uji',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/test-max',
            'surat_peminjaman' => $fakePdf,
        ])->assertSessionHasErrors(['description']);

        // 2. Malformed start_date pada submitChange mengembalikan error validasi (bukan HTTP 500)
        Storage::disk('local')->put('surat_peminjaman/old-orphan.pdf', "%PDF-1.4\nold\n%%EOF");
        $submission = Submission::create([
            'ticket_code' => 'VTR-202612-8801',
            'user_id' => $this->applicant->id,
            'title' => 'Agenda Uji Phase 2',
            'content_type' => 'poster',
            'description' => 'Deskripsi singkat.',
            'pic_name' => 'Pemohon Uji',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/p2-initial',
            'surat_peminjaman' => 'surat_peminjaman/old-orphan.pdf',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(4)->toDateString(),
            'status' => 'menunggu',
        ]);
        $submission->videotrons()->attach($this->videotron->id);

        $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'start_date' => 'bukan-tanggal-valid',
            'change_reason' => 'Menguji input tanggal rusak.',
        ])->assertSessionHasErrors(['start_date']);

        // 3. Mengganti PDF via submitChange menghapus PDF lama yang sudah tidak direferensikan
        Notification::fake();
        $newPdf = UploadedFile::fake()->createWithContent(
            'surat-pengganti.pdf',
            "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"
        );

        $this->actingAs($this->applicant)->post(route('pengajuan.change', $submission->ticket_code), [
            'surat_peminjaman' => $newPdf,
            'change_reason' => 'Mengganti surat permohonan dengan versi bertanda tangan.',
        ])->assertRedirect(route('pengajuan.index', ['status' => 'menunggu']));

        $submission->refresh();
        Storage::disk('local')->assertMissing('surat_peminjaman/old-orphan.pdf');
        Storage::disk('local')->assertExists($submission->surat_peminjaman);
    }

    public function test_m06_download_surat_sets_sandbox_csp_and_sso_exception_hides_raw_error(): void
    {
        Storage::disk('local')->put('surat_peminjaman/csp-test.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

        $submission = Submission::create([
            'ticket_code' => 'VTR-202612-8802',
            'user_id' => $this->applicant->id,
            'title' => 'Uji Header PDF',
            'content_type' => 'poster',
            'description' => 'Deskripsi.',
            'pic_name' => 'Pemohon Uji',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/p2-csp',
            'surat_peminjaman' => 'surat_peminjaman/csp-test.pdf',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(4)->toDateString(),
            'status' => 'menunggu',
        ]);

        $response = $this->actingAs($this->applicant)->get(route('pengajuan.surat', $submission->ticket_code));
        $response->assertOk();
        $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        // BridgeSSOService tidak boleh membocorkan pesan exception mentah ke pengguna
        config([
            'services.bridge_sso.enabled' => true,
            'services.bridge_sso.simulate' => false,
            'services.bridge_sso.base_url' => 'https://bridge.internal.test',
        ]);

        Http::fake(function () {
            throw new RuntimeException('cURL error 60: internal-host.local:8443 certificate verify failed');
        });

        $sso = new BridgeSSOService;
        $result = $sso->login('2208101001', 'rahasia123');

        $this->assertFalse($result['success']);
        $this->assertSame('exception', $result['status']);
        $this->assertStringNotContainsString('internal-host.local', $result['message']);
        $this->assertStringNotContainsString('cURL error 60', $result['message']);
    }
}
