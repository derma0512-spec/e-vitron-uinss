<?php

namespace App\Http\Requests;

use App\Models\Submission;
use App\Rules\SafePdfContent;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

class UpdateSubmissionByApplicantRequest extends FormRequest
{
    /**
     * Instance pengajuan yang sedang diperbarui oleh pemohon.
     */
    protected ?Submission $targetSubmission = null;

    /**
     * Ambil pengajuan milik pengguna berdasarkan parameter route ticket_code.
     */
    public function targetSubmission(): ?Submission
    {
        if ($this->targetSubmission === null && $this->user()) {
            $ticketCode = (string) $this->route('ticket_code');
            $this->targetSubmission = Submission::where('ticket_code', $ticketCode)
                ->where('user_id', $this->user()->id)
                ->first();
        }

        return $this->targetSubmission;
    }

    /**
     * Tentukan apakah pengguna yang sedang login diizinkan mengajukan perubahan.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Sanitasi input alasan perubahan dan tautan sebelum validasi.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'change_reason' => StoreSubmissionRequest::sanitizePlainText($this->input('change_reason')),
            'gdrive_link' => is_string($this->input('gdrive_link'))
                ? trim($this->input('gdrive_link'))
                : $this->input('gdrive_link'),
        ]);
    }

    /**
     * Aturan validasi pembaruan konten/jadwal oleh pemohon.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $submission = $this->targetSubmission();
        if (! $submission || ! $submission->canApplicantRequestChange()) {
            return [];
        }

        return [
            'change_reason' => 'required|string|min:5|max:500',
            'gdrive_link' => [
                'nullable',
                'url',
                'max:500',
                'regex:'.Submission::GDRIVE_URL_REGEX,
            ],
            'content_updated_in_same_drive' => 'nullable|boolean',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'surat_peminjaman' => [
                'nullable',
                'file',
                'mimes:pdf',
                'extensions:pdf',
                'max:2048',
                new SafePdfContent,
            ],
        ];
    }

    /**
     * Validasi lanjutan: pastikan minimal ada 1 perubahan nyata, tanggal valid, dan durasi sesuai kebijakan.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $submission = $this->targetSubmission();
                if (! $submission || ! $submission->canApplicantRequestChange()) {
                    return;
                }

                $today = now()->timezone('Asia/Jakarta')->startOfDay();
                $minDaysBefore = StoreSubmissionRequest::resolveMinDaysBefore();
                $minStartDate = $today->copy()->addDays($minDaysBefore);
                $existingStart = $submission->start_date?->toDateString();
                $existingEnd = $submission->end_date?->toDateString();

                $newStart = $this->filled('start_date') ? Carbon::parse((string) $this->input('start_date'))->toDateString() : $existingStart;
                $newEnd = $this->filled('end_date') ? Carbon::parse((string) $this->input('end_date'))->toDateString() : $existingEnd;
                $newGdrive = $this->filled('gdrive_link') ? trim((string) $this->input('gdrive_link')) : (string) $submission->gdrive_link;

                $startChanged = $newStart !== $existingStart;
                $endChanged = $newEnd !== $existingEnd;
                $gdriveChanged = $newGdrive !== '' && $newGdrive !== (string) $submission->gdrive_link;
                $contentUpdatedInSameDrive = $this->boolean('content_updated_in_same_drive');
                $suratChanged = $this->hasFile('surat_peminjaman');

                if (! $startChanged && ! $endChanged && ! $gdriveChanged && ! $contentUpdatedInSameDrive && ! $suratChanged) {
                    $validator->errors()->add(
                        'change_reason',
                        'Minimal ubah tautan Google Drive, centang pembaruan file di folder yang sama, ubah tanggal tayang, atau lampirkan surat permohonan baru.'
                    );

                    return;
                }

                if ($startChanged && $newStart !== null) {
                    $parsedNewStart = Carbon::parse($newStart, 'Asia/Jakarta')->startOfDay();
                    if ($parsedNewStart->lt($minStartDate)) {
                        $validator->errors()->add(
                            'start_date',
                            $minDaysBefore > 0
                                ? "Tanggal mulai baru minimal H-{$minDaysBefore} ({$minDaysBefore} hari dari hari ini) sesuai ketentuan layanan."
                                : 'Tanggal mulai baru tidak boleh berada di masa lalu.'
                        );
                    }
                }

                if ($endChanged && $newEnd !== null) {
                    $parsedNewEnd = Carbon::parse($newEnd, 'Asia/Jakarta')->startOfDay();
                    if ($parsedNewEnd->lt($today)) {
                        $validator->errors()->add('end_date', 'Tanggal selesai baru tidak boleh berada di masa lalu.');
                    }
                }

                if ($newStart !== null && $newEnd !== null) {
                    $parsedStart = Carbon::parse($newStart, 'Asia/Jakarta')->startOfDay();
                    $parsedEnd = Carbon::parse($newEnd, 'Asia/Jakarta')->startOfDay();

                    if ($parsedEnd->lt($parsedStart)) {
                        $validator->errors()->add('end_date', 'Tanggal selesai tidak boleh lebih awal dari tanggal mulai.');
                    } else {
                        $maxDisplayDays = (int) setting('max_display_days', 0);
                        if (($startChanged || $endChanged) && $maxDisplayDays > 0 && ($parsedStart->diffInDays($parsedEnd) + 1) > $maxDisplayDays) {
                            $validator->errors()->add(
                                'end_date',
                                "Maksimal durasi penayangan per pengajuan adalah {$maxDisplayDays} hari."
                            );
                        }
                    }
                }
            },
        ];
    }

    /**
     * Pesan kesalahan validasi berbahasa Indonesia untuk form perubahan pemohon.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'change_reason.required' => 'Alasan perubahan wajib diisi agar admin memahami pembaruan Anda.',
            'change_reason.min' => 'Alasan perubahan minimal 5 karakter.',
            'change_reason.max' => 'Alasan perubahan maksimal 500 karakter.',
            'gdrive_link.url' => 'Format link Google Drive harus berupa URL yang valid.',
            'gdrive_link.regex' => 'Hanya menerima tautan berkas/folder resmi dari Google Drive (misal: https://drive.google.com/...).',
            'start_date.date' => 'Format tanggal mulai tidak valid.',
            'end_date.date' => 'Format tanggal selesai tidak valid.',
            'surat_peminjaman.mimes' => 'Berkas surat permohonan harus berformat PDF.',
            'surat_peminjaman.extensions' => 'Berkas surat permohonan harus berformat PDF.',
            'surat_peminjaman.max' => 'Ukuran berkas surat permohonan maksimal 2 MB.',
        ];
    }
}
