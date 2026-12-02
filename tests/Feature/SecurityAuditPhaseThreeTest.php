<?php

namespace Tests\Feature;

use App\Models\Submission;
use App\Models\User;
use App\Rules\SafePdfContent;
use App\Services\BridgeSSOService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\TestCase;

class SecurityAuditPhaseThreeTest extends TestCase
{
    use RefreshDatabase;

    protected User $applicant;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->applicant = User::factory()->create([
            'name' => 'Pemohon Uji P3',
            'email' => 'pemohon.p3@uinssc.ac.id',
            'identifier' => '2208108888',
            'role' => 'mahasiswa',
            'account_status' => 'approved',
        ]);
    }

    public function test_l01_notification_read_and_redirect_blocks_external_open_redirect_urls(): void
    {
        $externalId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $externalId,
            'type' => 'App\\Notifications\\SubmissionStatusUpdated',
            'notifiable_type' => User::class,
            'notifiable_id' => $this->applicant->id,
            'data' => json_encode(['url' => 'https://evil.example/phish']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->applicant)
            ->get(route('notifikasi.read', $externalId))
            ->assertRedirect(route('notifikasi.index'));

        $protoRelId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $protoRelId,
            'type' => 'App\\Notifications\\SubmissionStatusUpdated',
            'notifiable_type' => User::class,
            'notifiable_id' => $this->applicant->id,
            'data' => json_encode(['url' => '//evil.example/phish']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->applicant)
            ->get(route('notifikasi.read', $protoRelId))
            ->assertRedirect(route('notifikasi.index'));

        $internalId = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $internalId,
            'type' => 'App\\Notifications\\SubmissionStatusUpdated',
            'notifiable_type' => User::class,
            'notifiable_id' => $this->applicant->id,
            'data' => json_encode(['url' => '/pengajuan?status=menunggu']),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($this->applicant)
            ->get(route('notifikasi.read', $internalId))
            ->assertRedirect('/pengajuan?status=menunggu');
    }

    public function test_l02_bridge_sso_profile_parser_rejects_unsafe_avatar_schemes_and_traversal(): void
    {
        $sso = new BridgeSSOService;

        $unsafeScheme = $sso->parseProfileData([
            'nama' => 'Mahasiswa Uji',
            'avatar_url' => 'javascript:void(0)',
        ], '2208108888');
        $this->assertNull($unsafeScheme['avatar_url']);

        $traversal = $sso->parseProfileData([
            'nama' => 'Mahasiswa Uji',
            'foto' => '../../../.env',
        ], '2208108888');
        $this->assertNull($traversal['avatar_url']);

        $validHttps = $sso->parseProfileData([
            'nama' => 'Mahasiswa Uji',
            'avatar_url' => 'https://portal.uinssc.ac.id/foto/2208108888.jpg',
        ], '2208108888');
        $this->assertSame('https://portal.uinssc.ac.id/foto/2208108888.jpg', $validHttps['avatar_url']);
    }

    public function test_l03_safe_pdf_content_rejects_short_php_and_active_pdf_scripts_and_enforces_prefix(): void
    {
        $shortTagPdf = UploadedFile::fake()->createWithContent('short.pdf', "%PDF-1.4\n<?= 1 ?>\n%%EOF");
        $jsPdf = UploadedFile::fake()->createWithContent('js.pdf', "%PDF-1.4\n1 0 obj << /OpenAction << /S /JavaScript /JS (1) >> >> endobj\n%%EOF");
        $cleanPdf = UploadedFile::fake()->createWithContent('clean.pdf', "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF");

        $this->assertTrue(Validator::make(['file' => $shortTagPdf], ['file' => [new SafePdfContent]])->fails());
        $this->assertTrue(Validator::make(['file' => $jsPdf], ['file' => [new SafePdfContent]])->fails());
        $this->assertFalse(Validator::make(['file' => $cleanPdf], ['file' => [new SafePdfContent]])->fails());

        // downloadSurat harus menolak path di luar prefix surat_peminjaman/
        Storage::disk('local')->put('private_other/secret.pdf', "%PDF-1.4\nsecret\n%%EOF");

        $submission = Submission::create([
            'ticket_code' => 'VTR-202612-7701',
            'user_id' => $this->applicant->id,
            'title' => 'Uji Prefix Surat',
            'content_type' => 'poster',
            'description' => 'Deskripsi.',
            'pic_name' => 'Pemohon Uji P3',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/p3-prefix',
            'surat_peminjaman' => 'private_other/secret.pdf',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(4)->toDateString(),
            'status' => 'menunggu',
        ]);

        $this->actingAs($this->applicant)
            ->get(route('pengajuan.surat', $submission->ticket_code))
            ->assertNotFound();
    }

    public function test_l04_clean_user_demo_data_command_is_blocked_in_production(): void
    {
        $submission = Submission::create([
            'ticket_code' => 'VTR-202612-7702',
            'user_id' => $this->applicant->id,
            'title' => 'Data Produksi Aman',
            'content_type' => 'poster',
            'description' => 'Tidak boleh terhapus di produksi.',
            'pic_name' => 'Pemohon Uji P3',
            'whatsapp' => '081234567890',
            'gdrive_link' => 'https://drive.google.com/drive/folders/p3-prod',
            'start_date' => now()->timezone('Asia/Jakarta')->addDays(2)->toDateString(),
            'end_date' => now()->timezone('Asia/Jakarta')->addDays(4)->toDateString(),
            'status' => 'menunggu',
        ]);

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $this->artisan('sipetron:clean-user-demo-data', [
                'identifier' => $this->applicant->identifier,
                '--force' => true,
            ])->assertFailed();
        } finally {
            $this->app['env'] = $originalEnv;
        }

        $this->assertDatabaseHas('submissions', ['id' => $submission->id]);
    }
}
