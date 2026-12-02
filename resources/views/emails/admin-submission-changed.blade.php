<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $subjectTitle ?? 'Perubahan Pengajuan Pemohon - E-VITRON' }}</title>
</head>
<body style="margin: 0; padding: 0; background-color: #F5F8F5; font-family: 'Segoe UI', -apple-system, BlinkMacSystemFont, Roboto, Helvetica, Arial, sans-serif; color: #1A332C; -webkit-font-smoothing: antialiased; line-height: 1.6;">

    <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="background-color: #F5F8F5; padding: 30px 15px;">
        <tr>
            <td align="center">

                <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="max-width: 600px; background-color: #FFFFFF; border: 1px solid #DCE7DF; border-radius: 16px; overflow: hidden; box-shadow: 0 4px 20px rgba(15, 61, 46, 0.05);">

                    <!-- HEADER RESMI E-VITRON & UIN SSC -->
                    <tr>
                        <td style="background-color: #0F3D2E; padding: 24px 30px; text-align: center;">
                            <div style="font-size: 20px; font-weight: 800; letter-spacing: 0.5px; color: #FFFFFF; margin-bottom: 2px;">
                                E-VITRON
                            </div>
                            <div style="font-size: 13px; font-weight: 600; color: #D9A441; letter-spacing: 0.3px; text-transform: uppercase;">
                                UIN Siber Syekh Nurjati Cirebon
                            </div>
                            <div style="font-size: 11px; color: #A3C9B8; margin-top: 4px;">
                                Notifikasi Internal Tim Admin &amp; Kurasi Videotron
                            </div>
                        </td>
                    </tr>

                    <!-- BANNER PERUBAHAN PEMOHON -->
                    <tr>
                        <td style="padding: 24px 30px 0 30px;">
                            <div style="background-color: #FFF8E1; border: 1px solid #FFE082; border-radius: 12px; padding: 14px 18px; text-align: center;">
                                <div style="font-size: 11px; font-weight: 800; letter-spacing: 0.8px; text-transform: uppercase; color: #B45309; margin-bottom: 4px;">
                                    TINDAK LANJUT KURASI DIPERLUKAN
                                </div>
                                <div style="font-size: 17px; font-weight: 700; color: #92400E;">
                                    Pemohon Mengajukan Perubahan Konten / Jadwal
                                </div>
                            </div>
                        </td>
                    </tr>

                    <!-- BODY -->
                    <tr>
                        <td style="padding: 22px 30px 10px 30px;">
                            <p style="margin: 0 0 14px 0; font-size: 14px; color: #1A332C;">
                                Yth. <strong>Tim Admin E-VITRON</strong>,
                            </p>

                            <p style="margin: 0 0 18px 0; font-size: 13.5px; color: #405B50; line-height: 1.6;">
                                Pemohon baru saja memperbarui data pengajuan penayangan videotron. Status pengajuan otomatis dikembalikan ke antrean <strong>Perlu Direview</strong> agar tim admin dapat memeriksa materi atau jadwal terbaru sebelum ditayangkan.
                            </p>

                            <!-- ALASAN PERUBAHAN -->
                            <div style="background-color: #FFFBEB; border-left: 4px solid #D97706; border-top: 1px solid #FDE68A; border-right: 1px solid #FDE68A; border-bottom: 1px solid #FDE68A; border-radius: 0 10px 10px 0; padding: 14px 16px; margin: 0 0 18px 0;">
                                <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: #B45309; margin-bottom: 5px;">
                                    Alasan Perubahan dari Pemohon:
                                </div>
                                <div style="font-size: 13px; color: #1A332C; font-style: italic; line-height: 1.5;">
                                    "{!! nl2br(e($changeReason)) !!}"
                                </div>
                            </div>

                            <!-- DAFTAR PERUBAHAN -->
                            @if(!empty($changeDetails))
                                <div style="background-color: #F0FDF4; border: 1px solid #BBF7D0; border-radius: 12px; padding: 14px 16px; margin-bottom: 18px;">
                                    <div style="font-size: 11.5px; font-weight: 700; color: #166534; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 8px;">
                                        Bagian yang Diperbarui:
                                    </div>
                                    <ul style="margin: 0; padding-left: 18px; font-size: 12.5px; color: #14532D; line-height: 1.65;">
                                        @foreach($changeDetails as $detail)
                                            <li style="margin-bottom: 4px;">{{ $detail }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            <!-- RINCIAN PENGAJUAN -->
                            <div style="background-color: #F8FAF8; border: 1px solid #E2ECE5; border-radius: 12px; padding: 16px 18px; margin-bottom: 22px;">
                                <div style="font-size: 12px; font-weight: 700; color: #0F3D2E; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 12px; border-bottom: 1px dashed #DCE7DF; padding-bottom: 8px;">
                                    Rincian Pengajuan Terkini
                                </div>

                                <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" style="font-size: 12.5px;">
                                    <tr>
                                        <td width="36%" style="padding: 4px 0; color: #647B71;">Nomor Tiket</td>
                                        <td width="4%" style="padding: 4px 0; color: #647B71;">:</td>
                                        <td width="60%" style="padding: 4px 0; font-weight: 700; color: #0F3D2E; font-family: monospace; font-size: 13px;">
                                            {{ $submission->ticket_code }}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style="padding: 4px 0; color: #647B71;">Judul Kegiatan</td>
                                        <td style="padding: 4px 0; color: #647B71;">:</td>
                                        <td style="padding: 4px 0; font-weight: 600; color: #1A332C;">
                                            {{ $submission->title }}
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style="padding: 4px 0; color: #647B71;">Pemohon / PIC</td>
                                        <td style="padding: 4px 0; color: #647B71;">:</td>
                                        <td style="padding: 4px 0; color: #1A332C;">
                                            {{ $submission->pic_name ?: ($submission->user?->name ?? '-') }}
                                            @if($submission->organization)
                                                ({{ $submission->organization }})
                                            @endif
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style="padding: 4px 0; color: #647B71;">Status Sebelumnya</td>
                                        <td style="padding: 4px 0; color: #647B71;">:</td>
                                        <td style="padding: 4px 0; color: #1A332C; text-transform: capitalize;">
                                            {{ $previousStatusLabel }} &rarr; <strong>Perlu Direview</strong>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style="padding: 4px 0; color: #647B71;">Periode Tayang</td>
                                        <td style="padding: 4px 0; color: #647B71;">:</td>
                                        <td style="padding: 4px 0; color: #1A332C; font-weight: 600;">
                                            {{ $submission->start_date ? $submission->start_date->locale('id')->translatedFormat('d M Y') : '-' }} s.d. {{ $submission->end_date ? $submission->end_date->locale('id')->translatedFormat('d M Y') : '-' }}
                                        </td>
                                    </tr>
                                    @if($submission->videotrons && $submission->videotrons->isNotEmpty())
                                        <tr>
                                            <td style="padding: 4px 0; color: #647B71;">Titik Videotron</td>
                                            <td style="padding: 4px 0; color: #647B71;">:</td>
                                            <td style="padding: 4px 0; color: #1A332C;">
                                                {{ $submission->videotrons->pluck('name')->implode(', ') }}
                                            </td>
                                        </tr>
                                    @endif
                                </table>
                            </div>

                            <!-- TOMBOL CTA -->
                            <table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%">
                                <tr>
                                    <td align="center" style="padding-bottom: 12px;">
                                        <a href="{{ $adminUrl }}"
                                           target="_blank"
                                           style="display: inline-block; background-color: #0F3D2E; color: #FFFFFF; font-weight: 700; font-size: 13.5px; text-decoration: none; padding: 13px 28px; border-radius: 10px; box-shadow: 0 4px 12px rgba(15, 61, 46, 0.25);">
                                            Periksa Perubahan di Panel Admin &rarr;
                                        </a>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin: 8px 0 0 0; font-size: 12px; color: #854D0E; text-align: center; line-height: 1.5;">
                                Jika materi sebelumnya sudah diunduh ke perangkat videotron, pastikan untuk mengunduh ulang materi terbaru dari tautan Google Drive yang diperbarui.
                            </p>
                        </td>
                    </tr>

                    <!-- FOOTER -->
                    <tr>
                        <td style="background-color: #FAFBF9; border-top: 1px solid #EAEFEA; padding: 20px 30px; text-align: center;">
                            <div style="font-size: 12px; font-weight: 700; color: #0F3D2E; margin-bottom: 4px;">
                                Sistem Pengelolaan Layanan Videotron (E-VITRON)
                            </div>
                            <div style="font-size: 11px; color: #647B71; line-height: 1.5;">
                                UPT TIK &bull; UIN Siber Syekh Nurjati Cirebon
                            </div>
                            <div style="font-size: 10.5px; color: #94A3B8; border-top: 1px solid #E2E8F0; padding-top: 10px; margin-top: 8px;">
                                Email ini dikirim secara otomatis oleh sistem E-VITRON.
                            </div>
                        </td>
                    </tr>

                </table>

            </td>
        </tr>
    </table>

</body>
</html>
