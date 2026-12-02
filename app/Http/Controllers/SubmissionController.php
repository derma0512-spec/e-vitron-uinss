<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSubmissionRequest;
use App\Http\Requests\SubmitRevisionRequest;
use App\Http\Requests\UpdateSubmissionByApplicantRequest;
use App\Models\Submission;
use App\Models\SubmissionRevision;
use App\Models\User;
use App\Models\Videotron;
use App\Notifications\AdminSubmissionChangedNotification;
use Dompdf\Dompdf;
use Dompdf\Options;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification as MailNotificationFacade;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;

class SubmissionController extends Controller
{
    /**
     * Menampilkan daftar pengajuan milik pengguna yang sedang login beserta filter status dan pencarian.
     */
    public function index(Request $request): View
    {
        $user = Auth::user();
        $currentStatus = $request->query('status');
        $search = $request->query('search');

        $today = now()->timezone('Asia/Jakarta')->toDateString();
        $caseSql = Submission::getDisplayStatusCaseSql('submissions', $today);

        $query = Submission::where('user_id', $user->id)
            ->with('videotrons')
            ->latest();

        if ($currentStatus) {
            if ($currentStatus === 'tayang') {
                $query->whereRaw("({$caseSql}) = 'tayang'");
            } elseif ($currentStatus === 'disetujui' || $currentStatus === 'terjadwal') {
                $query->whereRaw("({$caseSql}) IN ('terjadwal', 'disetujui')");
            } elseif (in_array($currentStatus, ['menunggu', 'revisi', 'selesai', 'ditolak', 'dibatalkan'], true)) {
                $query->whereRaw("({$caseSql}) = ?", [$currentStatus]);
            }
        }

        if (! empty(trim((string) $search))) {
            $term = addcslashes(trim((string) $search), '\\%_');
            $query->where(function ($q) use ($term) {
                $q->where('title', 'like', "%{$term}%")
                    ->orWhere('ticket_code', 'like', "%{$term}%")
                    ->orWhere('organization', 'like', "%{$term}%")
                    ->orWhereHas('videotrons', function ($vq) use ($term) {
                        $vq->where('name', 'like', "%{$term}%")
                            ->orWhere('location', 'like', "%{$term}%");
                    });
            });
        }

        $openTicket = $request->query('open');
        $fromNotification = false;

        $perPage = (int) $request->query('per_page', 9);
        if (! in_array($perPage, [6, 9, 12, 18, 24], true)) {
            $perPage = 9;
        }

        $submissions = $query->paginate($perPage)->withQueryString();

        $displayCounts = Submission::getDisplayStatusCounts(null, null, $user->id);
        $statusCounts = array_merge([
            'all' => array_sum($displayCounts),
        ], $displayCounts);
        $statusCounts['disetujui'] = $displayCounts['terjadwal'] ?? 0;

        if ($request->ajax() || $request->header('X-Requested-With') === 'XMLHttpRequest') {
            return view('pengajuan.partials.submissions-grid', compact('submissions', 'statusCounts', 'currentStatus', 'search', 'perPage', 'fromNotification', 'openTicket'));
        }

        return view('pengajuan.index', compact('submissions', 'statusCounts', 'currentStatus', 'search', 'perPage', 'fromNotification', 'openTicket'));
    }

    /**
     * Menampilkan formulir pengajuan bertahap (Wizard) jika layanan sedang dibuka.
     */
    public function create(): View|RedirectResponse
    {
        if (! setting('service_active', true)) {
            return redirect()->route('pengajuan.index');
        }

        $videotrons = Videotron::orderBy('id')->get();

        return view('pengajuan.wizard', compact('videotrons'));
    }

    /**
     * Memproses penyimpanan pengajuan baru ke database dan membuat kode tiket unik.
     */
    public function store(StoreSubmissionRequest $request): RedirectResponse
    {
        if (! setting('service_active', true)) {
            return redirect()->route('pengajuan.index');
        }

        // Cek batasan maksimal hari tayang jika kebijakan pembatasan aktif (> 0)
        $maxDisplayDays = (int) setting('max_display_days', 0);
        if ($maxDisplayDays > 0) {
            $startDate = Carbon::parse($request->start_date);
            $endDate = Carbon::parse($request->end_date);
            if ($startDate->diffInDays($endDate) + 1 > $maxDisplayDays) {
                return back()->withInput()->withErrors([
                    'end_date' => "Maksimal durasi penayangan per pengajuan adalah {$maxDisplayDays} hari.",
                ]);
            }
        }

        // Verifikasi bahwa videotron yang dipilih tidak dalam kondisi gangguan atau nonaktif
        $invalidVideotrons = Videotron::whereIn('id', $request->videotrons)
            ->where(function ($query) {
                $query->where('is_active', false)
                    ->orWhereIn('condition', ['gangguan', 'dalam_perbaikan']);
            })
            ->count();

        if ($invalidVideotrons > 0) {
            return back()->withInput()->withErrors([
                'videotrons' => 'Satu atau lebih perangkat videotron yang Anda pilih sedang dalam perbaikan atau tidak aktif.',
            ]);
        }

        $suratPath = null;
        if ($request->hasFile('surat_peminjaman')) {
            $suratPath = $request->file('surat_peminjaman')->store('surat_peminjaman', 'local');
        }

        $validated = $request->validated();
        $submission = null;
        $maxAttempts = 3;

        try {
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                try {
                    $submission = DB::transaction(function () use ($validated, $suratPath) {
                        $prefix = 'VTR-'.now()->format('Ym').'-';
                        $latestCode = Submission::query()
                            ->where('ticket_code', 'like', $prefix.'%')
                            ->lockForUpdate()
                            ->orderByDesc('ticket_code')
                            ->value('ticket_code');

                        $sequence = 1;
                        if (is_string($latestCode) && str_starts_with($latestCode, $prefix)) {
                            $sequence = ((int) substr($latestCode, strlen($prefix))) + 1;
                        }

                        $ticketCode = $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
                        while (Submission::where('ticket_code', $ticketCode)->exists()) {
                            $sequence++;
                            $ticketCode = $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
                        }

                        $submission = Submission::create([
                            'ticket_code' => $ticketCode,
                            'user_id' => Auth::id(),
                            'title' => $validated['title'],
                            'content_type' => $validated['content_type'],
                            'description' => $validated['description'],
                            'pic_name' => $validated['pic_name'],
                            'organization' => $validated['organization'] ?? null,
                            'whatsapp' => $validated['whatsapp'],
                            'gdrive_link' => $validated['gdrive_link'],
                            'surat_peminjaman' => $suratPath,
                            'video_duration_seconds' => $validated['content_type'] === 'video' ? ($validated['video_duration_seconds'] ?? null) : null,
                            'start_date' => $validated['start_date'],
                            'end_date' => $validated['end_date'],
                            'status' => 'menunggu',
                        ]);

                        // Hubungkan ke perangkat videotron yang dipilih
                        $submission->videotrons()->attach($validated['videotrons']);

                        // Catat riwayat status awal
                        $submission->statusHistories()->create([
                            'user_id' => Auth::id(),
                            'from_status' => null,
                            'to_status' => 'menunggu',
                            'notes' => 'Pengajuan baru berhasil dikirimkan oleh pengaju.',
                        ]);

                        return $submission;
                    });

                    break;
                } catch (QueryException $e) {
                    $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
                    $isRetryable = in_array($sqlState, ['23000', '40001'], true)
                        || str_contains(strtolower($e->getMessage()), 'unique')
                        || str_contains(strtolower($e->getMessage()), 'deadlock');

                    if (! $isRetryable || $attempt === $maxAttempts) {
                        throw $e;
                    }
                }
            }
        } catch (Throwable $e) {
            if ($suratPath !== null) {
                Storage::disk('local')->delete($suratPath);
            }

            throw $e;
        }

        $startDate = $submission->start_date?->locale('id');
        $endDate = $submission->end_date?->locale('id');
        if ($startDate && $endDate) {
            if ($startDate->isSameDay($endDate)) {
                $periodFormatted = $startDate->translatedFormat('d M Y');
            } elseif ($startDate->isSameMonth($endDate) && $startDate->isSameYear($endDate)) {
                $periodFormatted = $startDate->translatedFormat('d').' - '.$endDate->translatedFormat('d M Y');
            } elseif ($startDate->isSameYear($endDate)) {
                $periodFormatted = $startDate->translatedFormat('d M').' - '.$endDate->translatedFormat('d M Y');
            } else {
                $periodFormatted = $startDate->translatedFormat('d M Y').' - '.$endDate->translatedFormat('d M Y');
            }
        } else {
            $periodFormatted = '-';
        }

        $submission->load('videotrons:id,name');

        return redirect()->route('pengajuan.create')
            ->with('submission_success', [
                'ticket_code' => $submission->ticket_code,
                'title' => $submission->title,
                'videotrons' => $submission->videotrons->pluck('name')->toArray(),
                'period' => $periodFormatted,
                'status' => 'Menunggu',
            ])
            ->with('success', 'Pengajuan berhasil dikirim! Kode Tiket: '.$submission->ticket_code);
    }

    /**
     * Menampilkan detail pengajuan (sebagai partial laci slide-over atau redirect ke halaman daftar).
     */
    public function show(Request $request, string $ticket_code): View|RedirectResponse
    {
        $submission = Submission::where('ticket_code', $ticket_code)
            ->where('user_id', Auth::id())
            ->with(['videotrons', 'revisions', 'statusHistories.user'])
            ->firstOrFail();

        if ($request->query('drawer') || $request->ajax() || $request->wantsJson()) {
            return view('pengajuan.partials.detail-drawer', compact('submission'));
        }

        $statusTab = match ($submission->display_status) {
            'terjadwal', 'disetujui' => 'disetujui',
            'revisi' => 'revisi',
            'tayang' => 'tayang',
            'ditolak' => 'ditolak',
            'selesai' => 'selesai',
            default => 'menunggu',
        };

        return redirect()->route('pengajuan.index', [
            'open' => $submission->ticket_code,
            'status' => $statusTab,
        ]);
    }

    /**
     * Mencetak bukti pengajuan penayangan dalam format PDF A4 Portrait menggunakan DomPDF.
     */
    public function printProof(string $ticket_code): Response
    {
        $submission = Submission::where('ticket_code', $ticket_code)
            ->where('user_id', Auth::id())
            ->with(['videotrons', 'user'])
            ->firstOrFail();

        $logoPath = public_path('images/uin-ssc-logo-official.png');
        if (! is_file($logoPath)) {
            $logoPath = public_path('images/uin-ssc-logo-transparent.png');
        }
        $logoBase64 = is_file($logoPath)
            ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoPath))
            : null;

        $printedAt = now()->timezone('Asia/Jakarta')->locale('id')->translatedFormat('d F Y, H:i').' WIB';

        $html = view('pengajuan.bukti-pengajuan-pdf', [
            'submission' => $submission,
            'logoBase64' => $logoBase64,
            'printedAt' => $printedAt,
        ])->render();

        $options = new Options;
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Helvetica');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = 'bukti-pengajuan-'.strtolower($submission->ticket_code).'.pdf';

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Membatalkan pengajuan penayangan yang masih berstatus menunggu oleh pengaju.
     */
    public function cancel(Request $request, string $ticket_code): JsonResponse|RedirectResponse
    {
        $result = DB::transaction(function () use ($ticket_code): array {
            $submission = Submission::where('ticket_code', $ticket_code)
                ->where('user_id', Auth::id())
                ->lockForUpdate()
                ->first();

            if (! $submission) {
                return ['state' => 'not_found', 'submission' => null];
            }

            if ($submission->status !== 'menunggu') {
                return ['state' => 'invalid_status', 'submission' => $submission];
            }

            $submission->update(['status' => 'dibatalkan']);

            $submission->statusHistories()->create([
                'user_id' => Auth::id(),
                'from_status' => 'menunggu',
                'to_status' => 'dibatalkan',
                'notes' => 'Dibatalkan oleh pengaju.',
            ]);

            return ['state' => 'cancelled', 'submission' => $submission];
        });

        if ($result['state'] === 'not_found') {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data pengajuan tidak ditemukan.',
                ], 404);
            }

            abort(404);
        }

        if ($result['state'] === 'invalid_status') {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Hanya pengajuan dengan status Menunggu yang dapat dibatalkan.',
                ], 422);
            }

            return back()->with('error', 'Hanya pengajuan dengan status Menunggu yang dapat dibatalkan.');
        }

        /** @var Submission $submission */
        $submission = $result['submission'];

        // Notifikasi ke seluruh Admin aktif
        $admins = User::activeAdmins()->get();
        foreach ($admins as $admin) {
            $notif = Notification::make()
                ->title('Pengajuan Dibatalkan')
                ->icon('heroicon-o-x-circle')
                ->iconColor('danger')
                ->body("Tiket {$submission->ticket_code} ({$submission->title}) telah dibatalkan oleh pihak pengaju.")
                ->actions([
                    Action::make('view')
                        ->label('Lihat Riwayat')
                        ->button()
                        ->size('xs')
                        ->url(route('filament.admin.pages.history-and-recap', ['selected' => $submission->id]))
                        ->markAsRead(),
                ]);

            $admin->notifyNow($notif->toDatabase());
        }

        session()->flash('success', 'Pengajuan berhasil dibatalkan.');

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Pengajuan berhasil dibatalkan.',
                'ticket_code' => $submission->ticket_code,
            ]);
        }

        return back()->with('success', 'Pengajuan berhasil dibatalkan.');
    }

    /**
     * Memproses pengiriman perbaikan revisi berkas surat atau tautan Google Drive oleh pengaju.
     */
    public function submitRevision(SubmitRevisionRequest $request, string $ticket_code): RedirectResponse
    {
        $submission = $request->targetSubmission() ?? Submission::where('ticket_code', $ticket_code)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        if (! Gate::allows('submitRevision', $submission)) {
            return back()->with('error', 'Pengajuan ini tidak sedang dalam status revisi.');
        }

        $validated = $request->validated();
        $expectedRevType = $submission->effective_revision_type;
        $newSuratPath = null;

        if (in_array($expectedRevType, ['surat', 'keduanya'], true) && $request->hasFile('surat_peminjaman')) {
            $newSuratPath = $request->file('surat_peminjaman')->store('surat_peminjaman', 'local');
        }

        $previousSuratPath = $submission->surat_peminjaman;

        try {
            $updated = DB::transaction(function () use ($submission, $validated, $newSuratPath, &$previousSuratPath): ?Submission {
                $locked = Submission::whereKey($submission->id)
                    ->where('user_id', Auth::id())
                    ->lockForUpdate()
                    ->first();

                if (! $locked || ! Gate::allows('submitRevision', $locked)) {
                    return null;
                }

                $previousSuratPath = $locked->surat_peminjaman;

                $revType = $locked->effective_revision_type;
                $allowMateri = in_array($revType, ['materi', 'keduanya'], true);
                $allowSurat = in_array($revType, ['surat', 'keduanya'], true);

                $validatedGdrive = ($allowMateri && ! empty($validated['gdrive_link']))
                    ? (string) $validated['gdrive_link']
                    : null;
                $validatedSuratPath = $allowSurat ? $newSuratPath : null;
                $userReply = (string) ($validated['user_reply'] ?? '');

                $latestRevision = $locked->latestRevision;
                if ($latestRevision) {
                    $latestRevision->update([
                        'user_reply' => $userReply,
                        'updated_gdrive_link' => $validatedGdrive,
                        'updated_surat_peminjaman' => $validatedSuratPath,
                        'resolved_at' => now(),
                    ]);
                }

                $updateData = [
                    'status' => 'menunggu',
                ];
                if ($validatedGdrive !== null) {
                    $updateData['gdrive_link'] = $validatedGdrive;
                }
                if ($validatedSuratPath !== null) {
                    $updateData['surat_peminjaman'] = $validatedSuratPath;
                }

                $locked->update($updateData);

                $locked->statusHistories()->create([
                    'user_id' => Auth::id(),
                    'from_status' => 'revisi',
                    'to_status' => 'menunggu',
                    'notes' => 'Pengaju telah mengirimkan revisi: '.$userReply,
                ]);

                return $locked;
            });
        } catch (Throwable $e) {
            if ($newSuratPath !== null) {
                Storage::disk('local')->delete($newSuratPath);
            }

            throw $e;
        }

        if (! $updated) {
            if ($newSuratPath !== null) {
                Storage::disk('local')->delete($newSuratPath);
            }

            return back()->with('error', 'Pengajuan ini tidak sedang dalam status revisi.');
        }

        $submission = $updated;

        if ($newSuratPath !== null && is_string($previousSuratPath) && $previousSuratPath !== $newSuratPath) {
            $this->deleteUnreferencedSurat($previousSuratPath);
        }

        // Notifikasi ke seluruh Admin aktif
        $admins = User::activeAdmins()->get();
        foreach ($admins as $admin) {
            $notif = Notification::make()
                ->title('Perbaikan Revisi Dikirim')
                ->icon('heroicon-o-arrow-path')
                ->iconColor('info')
                ->body("Pengaju telah mengirim perbaikan untuk tiket {$submission->ticket_code} ({$submission->title}).")
                ->actions([
                    Action::make('view')
                        ->label('Periksa Berkas')
                        ->button()
                        ->size('xs')
                        ->url(route('filament.admin.resources.submissions.index', ['selected' => $submission->id]))
                        ->markAsRead(),
                ]);

            $admin->notifyNow($notif->toDatabase());
        }

        return back()->with('success', 'Perbaikan berhasil dikirim kembali ke admin!');
    }

    /**
     * Memproses pengajuan perubahan konten (tautan Google Drive / surat) atau tanggal tayang oleh pemohon.
     */
    public function submitChange(UpdateSubmissionByApplicantRequest $request, string $ticket_code): RedirectResponse
    {
        $submission = $request->targetSubmission() ?? Submission::where('ticket_code', $ticket_code)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        if (! Gate::allows('requestChange', $submission)) {
            return back()->with('error', 'Perubahan konten atau jadwal hanya dapat diajukan pada pengajuan yang masih aktif.');
        }

        $cooldownRemaining = $submission->applicantChangeCooldownRemainingMinutes();
        if ($cooldownRemaining > 0) {
            return back()->with('error', "Anda baru saja mengirim perubahan untuk tiket ini. Mohon tunggu {$cooldownRemaining} menit sebelum mengirim perubahan berikutnya.");
        }

        $validated = $request->validated();
        $newSuratPath = null;
        if ($request->hasFile('surat_peminjaman')) {
            $newSuratPath = $request->file('surat_peminjaman')->store('surat_peminjaman', 'local');
        }

        try {
            $result = DB::transaction(function () use ($submission, $validated, $request, $newSuratPath): array {
                $locked = Submission::whereKey($submission->id)
                    ->where('user_id', Auth::id())
                    ->lockForUpdate()
                    ->first();

                if (! $locked || ! Gate::allows('requestChange', $locked)) {
                    return ['state' => 'forbidden'];
                }

                $lockedCooldown = $locked->applicantChangeCooldownRemainingMinutes();
                if ($lockedCooldown > 0) {
                    return ['state' => 'cooldown', 'minutes' => $lockedCooldown];
                }

                $previousStatus = $locked->status;
                $previousDisplayStatus = $locked->display_status;
                $previousStatusLabel = Submission::getStatusLabel($previousDisplayStatus, 'admin');

                $existingStart = $locked->start_date?->toDateString();
                $existingEnd = $locked->end_date?->toDateString();
                $existingGdrive = (string) $locked->gdrive_link;

                $newStart = ! empty($validated['start_date']) ? Carbon::parse((string) $validated['start_date'])->toDateString() : $existingStart;
                $newEnd = ! empty($validated['end_date']) ? Carbon::parse((string) $validated['end_date'])->toDateString() : $existingEnd;
                $newGdrive = ! empty($validated['gdrive_link']) ? trim((string) $validated['gdrive_link']) : $existingGdrive;

                $startChanged = $newStart !== $existingStart;
                $endChanged = $newEnd !== $existingEnd;
                $gdriveChanged = $newGdrive !== '' && $newGdrive !== $existingGdrive;
                $contentUpdatedInSameDrive = $request->boolean('content_updated_in_same_drive');
                $suratChanged = $newSuratPath !== null;
                $reason = trim((string) ($validated['change_reason'] ?? ''));

                $changeDetails = [];
                $changeTags = [];

                if ($gdriveChanged) {
                    $changeTags[] = 'Materi (Google Drive)';
                    $changeDetails[] = 'Tautan Google Drive materi diperbarui oleh pemohon.';
                } elseif ($contentUpdatedInSameDrive) {
                    $changeTags[] = 'Isi Materi (Folder Sama)';
                    $changeDetails[] = 'Isi file materi di dalam tautan/folder Google Drive yang sama telah diperbarui oleh pemohon.';
                }

                if ($startChanged || $endChanged) {
                    $changeTags[] = 'Jadwal Tayang';
                    $oldRange = ($locked->start_date ? $locked->start_date->locale('id')->translatedFormat('d M Y') : '-')
                        .' – '
                        .($locked->end_date ? $locked->end_date->locale('id')->translatedFormat('d M Y') : '-');
                    $newRange = ($newStart ? Carbon::parse($newStart)->locale('id')->translatedFormat('d M Y') : '-')
                        .' – '
                        .($newEnd ? Carbon::parse($newEnd)->locale('id')->translatedFormat('d M Y') : '-');
                    $changeDetails[] = "Jadwal tayang diubah: {$oldRange} → {$newRange}.";
                }

                if ($suratChanged) {
                    $changeTags[] = 'Surat Permohonan (PDF)';
                    $changeDetails[] = 'Berkas Surat Permohonan (PDF) baru dilampirkan.';
                }

                $summaryText = implode(' ', $changeDetails).' Alasan: '.$reason;

                $updateData = [
                    'status' => 'menunggu',
                    'last_applicant_change_at' => now(),
                    'last_applicant_change_summary' => $summaryText,
                ];

                if ($gdriveChanged) {
                    $updateData['gdrive_link'] = $newGdrive;
                }

                if ($startChanged) {
                    $updateData['start_date'] = $newStart;
                }

                if ($endChanged) {
                    $updateData['end_date'] = $newEnd;
                }

                $previousSuratPath = $locked->surat_peminjaman;

                if ($suratChanged) {
                    $updateData['surat_peminjaman'] = $newSuratPath;
                }

                // Reset penanda unduh materi jika status sebelumnya sudah disetujui atau materi berubah
                if ($previousStatus === 'disetujui' || $gdriveChanged || $contentUpdatedInSameDrive) {
                    $updateData['material_downloaded_at'] = null;
                    $updateData['material_downloaded_by'] = null;
                }

                $locked->update($updateData);

                $locked->statusHistories()->create([
                    'user_id' => Auth::id(),
                    'from_status' => $previousStatus,
                    'to_status' => 'menunggu',
                    'notes' => 'Perubahan oleh pemohon: '.$summaryText,
                ]);

                return [
                    'state' => 'updated',
                    'submission' => $locked,
                    'previousSuratPath' => $previousSuratPath,
                    'changeTags' => $changeTags,
                    'changeDetails' => $changeDetails,
                    'reason' => $reason,
                    'previousStatusLabel' => $previousStatusLabel,
                ];
            });
        } catch (Throwable $e) {
            if ($newSuratPath !== null) {
                Storage::disk('local')->delete($newSuratPath);
            }

            throw $e;
        }

        if ($result['state'] !== 'updated') {
            if ($newSuratPath !== null) {
                Storage::disk('local')->delete($newSuratPath);
            }

            if ($result['state'] === 'cooldown') {
                return back()->with('error', "Anda baru saja mengirim perubahan untuk tiket ini. Mohon tunggu {$result['minutes']} menit sebelum mengirim perubahan berikutnya.");
            }

            return back()->with('error', 'Perubahan konten atau jadwal hanya dapat diajukan pada pengajuan yang masih aktif.');
        }

        if ($newSuratPath !== null && is_string($result['previousSuratPath'] ?? null) && $result['previousSuratPath'] !== $newSuratPath) {
            $this->deleteUnreferencedSurat($result['previousSuratPath']);
        }

        /** @var Submission $submission */
        $submission = $result['submission'];
        $submission->refresh()->loadMissing(['videotrons', 'user']);

        $this->notifyAdminsOfApplicantChange(
            $submission,
            $result['changeTags'],
            $result['changeDetails'],
            $result['reason'],
            $result['previousStatusLabel']
        );

        return redirect()
            ->route('pengajuan.index', ['status' => 'menunggu'])
            ->with('success', "Perubahan untuk tiket {$submission->ticket_code} berhasil dikirim dan menunggu verifikasi ulang admin.");
    }

    /**
     * Mengirim notifikasi portal (Filament Bell) dan email (via mailer/Brevo) kepada seluruh Admin aktif
     * serta alamat email notifikasi admin yang dikonfigurasi di Pengaturan Sistem.
     *
     * @param  array<int, string>  $changeTags
     * @param  array<int, string>  $changeDetails
     */
    private function notifyAdminsOfApplicantChange(
        Submission $submission,
        array $changeTags,
        array $changeDetails,
        string $reason,
        string $previousStatusLabel
    ): void {
        $admins = User::activeAdmins()->get();
        $tagsText = implode(', ', $changeTags);
        $shortReason = Str::limit($reason, 110);

        foreach ($admins as $admin) {
            $notif = Notification::make()
                ->title('Perubahan Pengajuan oleh Pemohon')
                ->icon('heroicon-o-pencil-square')
                ->iconColor('warning')
                ->body("Tiket {$submission->ticket_code} ({$submission->title}): {$tagsText} diperbarui. Alasan: \"{$shortReason}\"")
                ->actions([
                    Action::make('view')
                        ->label('Periksa Perubahan')
                        ->button()
                        ->size('xs')
                        ->url(route('filament.admin.resources.submissions.index', ['selected' => $submission->id, 'from' => 'notification']))
                        ->markAsRead(),
                ]);

            $admin->notifyNow($notif->toDatabase());
        }

        // Kumpulkan seluruh alamat email penerima (pengaturan admin_notification_emails + email akun Admin aktif)
        $recipientEmails = [];
        $configuredRaw = (string) setting('admin_notification_emails', '');
        foreach (preg_split('/[\s,;]+/', $configuredRaw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $rawEmail) {
            $email = strtolower(trim($rawEmail));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipientEmails[$email] = $email;
            }
        }

        foreach ($admins as $admin) {
            $email = strtolower(trim((string) $admin->email));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipientEmails[$email] = $email;
            }
        }

        if ($recipientEmails === []) {
            return;
        }

        $mailNotification = new AdminSubmissionChangedNotification(
            $submission,
            $reason,
            $changeDetails,
            $previousStatusLabel
        );

        foreach ($recipientEmails as $email) {
            try {
                MailNotificationFacade::route('mail', $email)->notify($mailNotification);
            } catch (Throwable $e) {
                Log::warning('Pengiriman email notifikasi perubahan pemohon ke admin gagal; notifikasi portal tetap tersimpan.', [
                    'submission_id' => $submission->id,
                    'ticket_code' => $submission->ticket_code,
                    'recipient_email' => $email,
                    'exception' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Mengalirkan berkas PDF surat permohonan secara aman (hanya pemilik pengajuan & Admin).
     */
    public function downloadSurat(Request $request, string $ticket_code): BinaryFileResponse
    {
        $submission = Submission::where('ticket_code', $ticket_code)->firstOrFail();

        Gate::authorize('downloadSurat', $submission);

        if (! $submission->surat_peminjaman) {
            abort(404);
        }

        $relativePath = ltrim((string) $submission->surat_peminjaman, '/');
        if (! str_starts_with($relativePath, 'surat_peminjaman/')
            || str_contains($relativePath, '..')
            || str_contains($relativePath, '\\')
            || str_contains($relativePath, "\0")) {
            abort(404);
        }

        if (Storage::disk('local')->exists($relativePath)) {
            $fullPath = Storage::disk('local')->path($relativePath);
        } elseif (Storage::disk('public')->exists($relativePath)) {
            $fullPath = Storage::disk('public')->path($relativePath);
        } else {
            abort(404);
        }

        $safeFilename = $this->sanitizePdfFilename($submission->surat_peminjaman_filename, 'Surat-Permohonan.pdf');
        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_INLINE,
            $safeFilename,
            'Surat-Permohonan.pdf'
        );

        return response()->file($fullPath, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition,
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-transform, max-age=0',
        ]);
    }

    /**
     * Hapus berkas surat lama jika sudah tidak direferensikan oleh pengajuan maupun riwayat revisi.
     */
    private function deleteUnreferencedSurat(string $path): void
    {
        $relativePath = ltrim($path, '/');
        if ($relativePath === ''
            || ! str_starts_with($relativePath, 'surat_peminjaman/')
            || str_contains($relativePath, '..')
            || str_contains($relativePath, '\\')
            || str_contains($relativePath, "\0")) {
            return;
        }

        $stillUsedInSubmission = Submission::where('surat_peminjaman', $relativePath)->exists();
        $stillUsedInRevision = SubmissionRevision::where('previous_surat_peminjaman', $relativePath)
            ->orWhere('updated_surat_peminjaman', $relativePath)
            ->exists();

        if (! $stillUsedInSubmission && ! $stillUsedInRevision) {
            Storage::disk('local')->delete($relativePath);
        }
    }

    /**
     * Membersihkan nama berkas PDF agar aman pada header HTTP Content-Disposition.
     */
    private function sanitizePdfFilename(?string $filename, string $fallback = 'Surat-Permohonan.pdf'): string
    {
        $clean = basename(str_replace('\\', '/', (string) $filename));
        $clean = preg_replace('/[\x00-\x1F\x7F"\';\\\\\/]+/', '', $clean) ?? '';
        $clean = trim($clean, ". \t\n\r\0\x0B");

        if ($clean === '') {
            return $fallback;
        }

        if (! str_ends_with(strtolower($clean), '.pdf')) {
            $clean .= '.pdf';
        }

        return $clean;
    }
}
