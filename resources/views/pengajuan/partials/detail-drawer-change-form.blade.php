@if($submission->canApplicantRequestChange())
    @php
        $origStartStr = $submission->start_date?->toDateString() ?? '';
        $origEndStr = $submission->end_date?->toDateString() ?? '';
        $todayWib = now()->timezone('Asia/Jakarta');
        $todayStr = $todayWib->toDateString();
        $todayDisplayIndo = $todayWib->locale('id')->isoFormat('D MMM');
        $isApprovedOrLive = $submission->status === 'disetujui';
        $maxDisplayDaysPolicy = (int) setting('max_display_days', 0);
        $extExample = $submission->content_type === 'poster' ? 'jpg' : 'mp4';
        $titleSlug = \Illuminate\Support\Str::of((string) $submission->title)
            ->replaceMatches('/[^a-zA-Z0-9\s]/', ' ')
            ->trim()
            ->explode(' ')
            ->filter()
            ->take(3)
            ->map(fn ($w) => ucfirst((string) $w))
            ->implode('');
        $titleSlug = $titleSlug !== '' ? substr($titleSlug, 0, 24) : 'JudulKegiatan';
    @endphp

    <div x-data="{
            open: false,
            origGdrive: @js((string) ($submission->gdrive_link ?? '')),
            gdrive: @js((string) ($submission->gdrive_link ?? '')),
            contentUpdatedInSameDrive: false,
            origStart: @js($origStartStr),
            startDate: @js($origStartStr),
            startDisplay: '',
            origEnd: @js($origEndStr),
            endDate: @js($origEndStr),
            endDisplay: '',
            todayStr: @js($todayStr),
            todayDisplayIndo: @js($todayDisplayIndo),
            maxDisplayDays: {{ $maxDisplayDaysPolicy }},
            showStartCal: false,
            showEndCal: false,
            startCalYear: {{ $submission->start_date ? (int) $submission->start_date->format('Y') : (int) $todayWib->format('Y') }},
            startCalMonth: {{ $submission->start_date ? ((int) $submission->start_date->format('n') - 1) : ((int) $todayWib->format('n') - 1) }},
            endCalYear: {{ $submission->end_date ? (int) $submission->end_date->format('Y') : (int) $todayWib->format('Y') }},
            endCalMonth: {{ $submission->end_date ? ((int) $submission->end_date->format('n') - 1) : ((int) $todayWib->format('n') - 1) }},
            monthNames: ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'],
            shortMonthNames: ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'],
            reason: '',
            fileName: '',
            fileSize: '',
            clientError: '',
            submitting: false,
            init() {
                this.startDisplay = this.formatDisplayShort(this.startDate);
                this.endDisplay = this.formatDisplayShort(this.endDate);
            },
            get hasChanges() {
                return (this.gdrive || '').trim() !== (this.origGdrive || '').trim()
                    || this.contentUpdatedInSameDrive
                    || this.startDate !== this.origStart
                    || this.endDate !== this.origEnd
                    || this.fileName !== '';
            },
            formatDisplayShort(dateStr) {
                if (!dateStr) return '';
                const parts = dateStr.split('-');
                if (parts.length !== 3) return dateStr;
                const d = parseInt(parts[2], 10);
                const m = parseInt(parts[1], 10) - 1;
                return `${d} ${this.shortMonthNames[m] || ''} ${parts[0]}`;
            },
            getMonthTitle(year, month) {
                return `${this.monthNames[month] || ''} ${year}`;
            },
            getCalendarDays(year, month, minDateStr, keepAllowedStr) {
                const firstDay = new Date(year, month, 1);
                const lastDay = new Date(year, month + 1, 0);
                const daysInMonth = lastDay.getDate();
                const paddingDays = (firstDay.getDay() + 6) % 7;
                const days = [];

                for (let i = 0; i < paddingDays; i++) {
                    days.push({ day: null, dateStr: '', isDisabled: true, isToday: false });
                }

                for (let d = 1; d <= daysInMonth; d++) {
                    const dateStr = `${year}-${String(month + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
                    let isDisabled = Boolean(minDateStr && dateStr < minDateStr);
                    if (keepAllowedStr && dateStr === keepAllowedStr) {
                        isDisabled = false;
                    }
                    days.push({
                        day: d,
                        dateStr,
                        isDisabled,
                        isToday: dateStr === this.todayStr
                    });
                }

                return days;
            },
            prevMonth(type) {
                if (type === 'start') {
                    if (this.startCalMonth === 0) {
                        this.startCalMonth = 11;
                        this.startCalYear--;
                    } else {
                        this.startCalMonth--;
                    }
                } else {
                    if (this.endCalMonth === 0) {
                        this.endCalMonth = 11;
                        this.endCalYear--;
                    } else {
                        this.endCalMonth--;
                    }
                }
            },
            nextMonth(type) {
                if (type === 'start') {
                    if (this.startCalMonth === 11) {
                        this.startCalMonth = 0;
                        this.startCalYear++;
                    } else {
                        this.startCalMonth++;
                    }
                } else {
                    if (this.endCalMonth === 11) {
                        this.endCalMonth = 0;
                        this.endCalYear++;
                    } else {
                        this.endCalMonth++;
                    }
                }
            },
            openCal(type) {
                if (type === 'start') {
                    this.showStartCal = !this.showStartCal;
                    this.showEndCal = false;
                    if (this.showStartCal && this.startDate) {
                        const p = this.startDate.split('-');
                        if (p.length === 3) {
                            this.startCalYear = parseInt(p[0], 10);
                            this.startCalMonth = parseInt(p[1], 10) - 1;
                        }
                    }
                } else {
                    this.showEndCal = !this.showEndCal;
                    this.showStartCal = false;
                    if (this.showEndCal && this.endDate) {
                        const p = this.endDate.split('-');
                        if (p.length === 3) {
                            this.endCalYear = parseInt(p[0], 10);
                            this.endCalMonth = parseInt(p[1], 10) - 1;
                        }
                    }
                }
                this.$nextTick(() => {
                    const pop = type === 'start' ? this.$refs.changeStartCal : this.$refs.changeEndCal;
                    if (pop && typeof pop.scrollIntoView === 'function') {
                        pop.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                    }
                });
            },
            selectDate(type, dateStr) {
                this.clientError = '';
                if (type === 'start') {
                    this.startDate = dateStr;
                    this.startDisplay = this.formatDisplayShort(dateStr);
                    this.showStartCal = false;
                    if (!this.endDate || this.endDate < dateStr) {
                        this.endDate = dateStr;
                        this.endDisplay = this.formatDisplayShort(dateStr);
                        const p = dateStr.split('-');
                        if (p.length === 3) {
                            this.endCalYear = parseInt(p[0], 10);
                            this.endCalMonth = parseInt(p[1], 10) - 1;
                        }
                    }
                } else {
                    this.endDate = dateStr;
                    this.endDisplay = this.formatDisplayShort(dateStr);
                    this.showEndCal = false;
                }
                if (document.activeElement && typeof document.activeElement.blur === 'function') {
                    document.activeElement.blur();
                }
            },
            handleSuratSelect(e) {
                const file = e.target.files && e.target.files[0];
                if (!file) {
                    this.clearSurat();
                    return;
                }
                if (file.type !== 'application/pdf' && !file.name.toLowerCase().endsWith('.pdf')) {
                    this.clientError = 'Berkas surat permohonan harus berformat PDF (.pdf).';
                    this.clearSurat();
                    return;
                }
                if (file.size > 2 * 1024 * 1024) {
                    this.clientError = 'Ukuran berkas surat permohonan maksimal 2 MB.';
                    this.clearSurat();
                    return;
                }
                this.clientError = '';
                this.fileName = file.name;
                this.fileSize = (file.size / 1024).toFixed(0) + ' KB';
            },
            clearSurat() {
                this.fileName = '';
                this.fileSize = '';
                if (this.$refs.changeSuratInput) {
                    this.$refs.changeSuratInput.value = '';
                }
            },
            resetForm() {
                this.gdrive = this.origGdrive;
                this.contentUpdatedInSameDrive = false;
                this.startDate = this.origStart;
                this.startDisplay = this.formatDisplayShort(this.origStart);
                this.endDate = this.origEnd;
                this.endDisplay = this.formatDisplayShort(this.origEnd);
                this.showStartCal = false;
                this.showEndCal = false;
                this.reason = '';
                this.clientError = '';
                this.clearSurat();
                this.open = false;
            },
            validateBeforeSubmit(e) {
                this.clientError = '';
                this.showStartCal = false;
                this.showEndCal = false;

                if (!this.hasChanges) {
                    e.preventDefault();
                    this.clientError = 'Minimal ubah tautan Google Drive, centang pembaruan file di folder yang sama, ubah tanggal tayang, atau lampirkan surat PDF baru.';
                    return false;
                }

                const cleanDrive = (this.gdrive || '').trim();
                if (cleanDrive && !/^https?:\/\/(drive|docs)\.google\.com\/[^\s]+$/i.test(cleanDrive)) {
                    e.preventDefault();
                    this.clientError = 'Hanya menerima tautan berkas/folder resmi Google Drive (drive.google.com).';
                    return false;
                }

                if (this.startDate !== this.origStart && this.startDate && this.startDate < this.todayStr) {
                    e.preventDefault();
                    this.clientError = 'Tanggal mulai baru tidak boleh berada di masa lalu.';
                    return false;
                }

                if (this.endDate !== this.origEnd && this.endDate && this.endDate < this.todayStr) {
                    e.preventDefault();
                    this.clientError = 'Tanggal selesai baru tidak boleh berada di masa lalu.';
                    return false;
                }

                if (this.startDate && this.endDate && this.endDate < this.startDate) {
                    e.preventDefault();
                    this.clientError = 'Tanggal selesai tidak boleh lebih awal dari tanggal mulai.';
                    return false;
                }

                if ((this.startDate !== this.origStart || this.endDate !== this.origEnd) && this.maxDisplayDays > 0 && this.startDate && this.endDate) {
                    const s = new Date(this.startDate);
                    const en = new Date(this.endDate);
                    const diffDays = Math.ceil(Math.abs(en - s) / (1000 * 60 * 60 * 24)) + 1;
                    if (diffDays > this.maxDisplayDays) {
                        e.preventDefault();
                        this.clientError = `Maksimal durasi penayangan adalah ${this.maxDisplayDays} hari.`;
                        return false;
                    }
                }

                if ((this.reason || '').trim().length < 5) {
                    e.preventDefault();
                    this.clientError = 'Alasan perubahan wajib diisi dengan jelas (minimal 5 karakter).';
                    return false;
                }

                this.submitting = true;
                return true;
            }
        }"
        @mousedown.window="
            if (showStartCal && $refs.startCalWrap && !$refs.startCalWrap.contains($event.target)) { showStartCal = false; }
            if (showEndCal && $refs.endCalWrap && !$refs.endCalWrap.contains($event.target)) { showEndCal = false; }
        "
        @keydown.escape.window.capture="
            if (showStartCal || showEndCal) {
                $event.stopImmediatePropagation();
                showStartCal = false;
                showEndCal = false;
                if (document.activeElement && typeof document.activeElement.blur === 'function') {
                    document.activeElement.blur();
                }
            }
        "
        class="rounded-xl border border-slate-200 bg-white shadow-2xs">

        {{-- Accordion Header Row (Clean, Seragam dengan Card Lain di Drawer) --}}
        <button type="button"
                @click="open = !open; showStartCal = false; showEndCal = false; clientError = ''"
                class="w-full flex items-center justify-between gap-3 p-3.5 sm:p-4 text-left hover:bg-slate-50/70 transition-colors duration-150 cursor-pointer select-none rounded-xl">
            <div class="flex items-center gap-2.5 min-w-0">
                <div class="h-8 w-8 rounded-lg bg-[#E8F3EC] text-[#0E4D3C] flex items-center justify-center shrink-0">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                    </svg>
                </div>
                <div class="min-w-0">
                    <span class="block text-xs font-bold text-slate-900 leading-snug">
                        Ubah Konten atau Jadwal Tayang
                    </span>
                    <span class="block text-[11px] text-slate-500 mt-0.5 truncate">
                        Perbarui link materi atau geser tanggal penayangan
                    </span>
                </div>
            </div>

            <svg class="w-4 h-4 text-slate-400 shrink-0 transition-transform duration-200" :class="open ? 'rotate-180 text-[#0E4D3C]' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2">
                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        {{-- Form Perubahan Inline --}}
        <form x-show="open"
              x-cloak
              x-transition:enter="transition ease-out duration-150"
              x-transition:enter-start="opacity-0 -translate-y-1"
              x-transition:enter-end="opacity-100 translate-y-0"
              action="{{ route('pengajuan.change', $submission->ticket_code) }}"
              method="POST"
              enctype="multipart/form-data"
              @submit="validateBeforeSubmit($event)"
              class="px-3.5 sm:px-4 pb-4 pt-3 border-t border-slate-100 space-y-3.5">
            @csrf

            {{-- 1. Tautan Google Drive Baru --}}
            <div class="space-y-1">
                <label class="block text-[10.5px] font-bold uppercase tracking-wider text-slate-600">
                    Tautan Google Drive Materi
                </label>
                <input type="url"
                       name="gdrive_link"
                       x-model="gdrive"
                       placeholder="https://drive.google.com/drive/folders/..."
                       class="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-slate-900 text-xs focus:outline-none focus:border-[#0E4D3C] focus:ring-1 focus:ring-[#0E4D3C] font-mono shadow-2xs transition-colors">
                <div class="text-[10.5px] leading-snug">
                    <span x-show="(gdrive || '').trim() === (origGdrive || '').trim()" class="text-slate-400">
                        Biarkan tautan sama jika hanya mengganti isi file di dalam folder Drive yang sama.
                    </span>
                    <span x-show="(gdrive || '').trim() !== '' && (gdrive || '').trim() !== (origGdrive || '').trim()" x-cloak class="text-emerald-700 font-semibold">
                        ✓ Tautan materi baru akan dikirim ke admin.
                    </span>
                </div>

                <label x-show="(gdrive || '').trim() === (origGdrive || '').trim()"
                       class="mt-1 flex items-start gap-2 rounded-lg border border-slate-200/90 bg-slate-50/70 hover:bg-slate-50 px-2.5 py-2 cursor-pointer select-none transition-colors">
                    <input type="checkbox"
                           name="content_updated_in_same_drive"
                           value="1"
                           x-model="contentUpdatedInSameDrive"
                           @change="clientError = ''"
                           class="mt-0.5 h-3.5 w-3.5 rounded border-slate-300 text-[#0E4D3C] focus:ring-[#0E4D3C] cursor-pointer shrink-0">
                    <span class="text-[11px] font-medium text-slate-700 leading-snug">
                        Saya sudah memperbarui file materi di dalam tautan/folder Google Drive yang sama
                    </span>
                </label>

                @if($submission->videotrons->count() > 1)
                    <div class="mt-1.5 rounded-xl bg-amber-50/80 border border-amber-200/80 p-2.5 text-[10.5px] text-amber-950 space-y-1.5">
                        <span class="font-bold block">Multi-Videotron ({{ $submission->videotrons->count() }} layar): gunakan 1 Folder Google Drive</span>
                        <span class="block text-amber-900/90">Contoh nama file di dalam folder:</span>
                        <div class="flex flex-wrap gap-1.5">
                            @foreach($submission->videotrons as $v)
                                @php
                                    $vSlug = preg_replace('/\s+/', '-', trim(preg_replace('/[^a-zA-Z0-9\s\-]/', '', (string) $v->name)));
                                @endphp
                                <span class="font-mono text-[10px] bg-white px-2 py-0.5 rounded-md border border-amber-200 text-slate-800">
                                    {{ $titleSlug }}_{{ $vSlug }}.{{ $extExample }}
                                </span>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>

            {{-- 2. Perubahan Tanggal Tayang (Custom Calendar Popover E-VITRON) --}}
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                {{-- Tanggal Mulai --}}
                <div x-ref="startCalWrap" class="relative space-y-1">
                    <label class="block text-[10.5px] font-bold uppercase tracking-wider text-slate-600">
                        Tanggal Mulai Tayang
                    </label>
                    <input type="hidden" name="start_date" :value="startDate">
                    <div class="relative">
                        <input type="text"
                               x-model="startDisplay"
                               readonly
                               @click="openCal('start')"
                               placeholder="Pilih tanggal mulai"
                               class="w-full pl-3 pr-9 py-2 bg-white border border-slate-300 rounded-xl text-slate-900 text-xs font-medium caret-transparent select-none focus:outline-none focus:border-[#0E4D3C] focus:ring-1 focus:ring-[#0E4D3C] cursor-pointer shadow-2xs transition-colors">
                        <button type="button"
                                @click="openCal('start')"
                                class="absolute right-1.5 top-1/2 -translate-y-1/2 w-7 h-7 rounded-lg flex items-center justify-center text-[#0E4D3C] hover:bg-[#EAF5F0] transition-colors cursor-pointer"
                                title="Pilih tanggal mulai">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                            </svg>
                        </button>
                    </div>

                    {{-- Popover Kalender Mulai --}}
                    <div x-show="showStartCal"
                         x-ref="changeStartCal"
                         x-cloak
                         x-transition:enter="transition ease-out duration-150"
                         x-transition:enter-start="opacity-0 translate-y-1 scale-98"
                         x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                         x-transition:leave="transition ease-in duration-100"
                         x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                         x-transition:leave-end="opacity-0 translate-y-1 scale-98"
                         class="absolute left-0 top-full mt-1.5 z-50 bg-white rounded-2xl shadow-xl ring-1 ring-black/5 border border-slate-200/90 p-3 w-[252px] select-none">
                        <div class="flex items-center justify-between mb-2">
                            <button type="button" @click.stop="prevMonth('start')" class="h-6 w-6 flex items-center justify-center rounded-lg text-slate-400 hover:text-[#0E4D3C] hover:bg-[#EAF5F0] transition-colors cursor-pointer">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                            </button>
                            <span class="font-montserrat font-bold text-xs text-[#0E4D3C]" x-text="getMonthTitle(startCalYear, startCalMonth)"></span>
                            <button type="button" @click.stop="nextMonth('start')" class="h-6 w-6 flex items-center justify-center rounded-lg text-slate-400 hover:text-[#0E4D3C] hover:bg-[#EAF5F0] transition-colors cursor-pointer">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                            </button>
                        </div>

                        <div class="grid grid-cols-7 mb-1.5 text-center">
                            <span class="text-[10px] font-bold text-slate-400">Sen</span>
                            <span class="text-[10px] font-bold text-slate-400">Sel</span>
                            <span class="text-[10px] font-bold text-slate-400">Rab</span>
                            <span class="text-[10px] font-bold text-slate-400">Kam</span>
                            <span class="text-[10px] font-bold text-slate-400">Jum</span>
                            <span class="text-[10px] font-bold text-slate-400">Sab</span>
                            <span class="text-[10px] font-bold text-slate-400">Min</span>
                        </div>

                        <div class="grid grid-cols-7 gap-1 text-center">
                            <template x-for="(cell, idx) in getCalendarDays(startCalYear, startCalMonth, todayStr, origStart)" :key="`sc-${idx}`">
                                <div class="h-7 w-7 mx-auto flex items-center justify-center">
                                    <template x-if="cell.day">
                                        <button type="button"
                                                @click.stop="selectDate('start', cell.dateStr)"
                                                :disabled="cell.isDisabled"
                                                class="h-7 w-7 flex items-center justify-center text-[11px] rounded-full transition-all"
                                                :class="{
                                                    'bg-[#0E4D3C] text-white font-bold shadow-xs scale-105': startDate === cell.dateStr && !cell.isDisabled,
                                                    'border-2 border-[#0E4D3C] text-[#0E4D3C] font-bold': cell.isToday && startDate !== cell.dateStr && !cell.isDisabled,
                                                    'text-slate-300 cursor-not-allowed pointer-events-none': cell.isDisabled,
                                                    'text-slate-700 hover:bg-slate-100 font-semibold cursor-pointer': !cell.isDisabled && startDate !== cell.dateStr && !cell.isToday
                                                }"
                                                x-text="cell.day">
                                        </button>
                                    </template>
                                </div>
                            </template>
                        </div>

                        <div class="mt-2.5 pt-2 border-t border-slate-100 flex items-center justify-between text-[10px] text-slate-500">
                            <span class="flex items-center gap-1.5">
                                <span class="inline-block w-2.5 h-2.5 rounded-full border-2 border-[#0E4D3C]/70"></span>
                                <span>Hari ini (<span x-text="todayDisplayIndo"></span>)</span>
                            </span>
                            <span class="font-bold text-[#0E4D3C]">Tanggal mulai</span>
                        </div>
                    </div>
                </div>

                {{-- Tanggal Selesai --}}
                <div x-ref="endCalWrap" class="relative space-y-1">
                    <label class="block text-[10.5px] font-bold uppercase tracking-wider text-slate-600">
                        Tanggal Selesai Tayang
                    </label>
                    <input type="hidden" name="end_date" :value="endDate">
                    <div class="relative">
                        <input type="text"
                               x-model="endDisplay"
                               readonly
                               @click="openCal('end')"
                               placeholder="Pilih tanggal selesai"
                               class="w-full pl-3 pr-9 py-2 bg-white border border-slate-300 rounded-xl text-slate-900 text-xs font-medium caret-transparent select-none focus:outline-none focus:border-[#0E4D3C] focus:ring-1 focus:ring-[#0E4D3C] cursor-pointer shadow-2xs transition-colors">
                        <button type="button"
                                @click="openCal('end')"
                                class="absolute right-1.5 top-1/2 -translate-y-1/2 w-7 h-7 rounded-lg flex items-center justify-center text-[#0E4D3C] hover:bg-[#EAF5F0] transition-colors cursor-pointer"
                                title="Pilih tanggal selesai">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                            </svg>
                        </button>
                    </div>

                    {{-- Popover Kalender Selesai --}}
                    <div x-show="showEndCal"
                         x-ref="changeEndCal"
                         x-cloak
                         x-transition:enter="transition ease-out duration-150"
                         x-transition:enter-start="opacity-0 translate-y-1 scale-98"
                         x-transition:enter-end="opacity-100 translate-y-0 scale-100"
                         x-transition:leave="transition ease-in duration-100"
                         x-transition:leave-start="opacity-100 translate-y-0 scale-100"
                         x-transition:leave-end="opacity-0 translate-y-1 scale-98"
                         class="absolute left-0 sm:left-auto sm:right-0 top-full mt-1.5 z-50 bg-white rounded-2xl shadow-xl ring-1 ring-black/5 border border-slate-200/90 p-3 w-[252px] select-none">
                        <div class="flex items-center justify-between mb-2">
                            <button type="button" @click.stop="prevMonth('end')" class="h-6 w-6 flex items-center justify-center rounded-lg text-slate-400 hover:text-[#0E4D3C] hover:bg-[#EAF5F0] transition-colors cursor-pointer">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
                            </button>
                            <span class="font-montserrat font-bold text-xs text-[#0E4D3C]" x-text="getMonthTitle(endCalYear, endCalMonth)"></span>
                            <button type="button" @click.stop="nextMonth('end')" class="h-6 w-6 flex items-center justify-center rounded-lg text-slate-400 hover:text-[#0E4D3C] hover:bg-[#EAF5F0] transition-colors cursor-pointer">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
                            </button>
                        </div>

                        <div class="grid grid-cols-7 mb-1.5 text-center">
                            <span class="text-[10px] font-bold text-slate-400">Sen</span>
                            <span class="text-[10px] font-bold text-slate-400">Sel</span>
                            <span class="text-[10px] font-bold text-slate-400">Rab</span>
                            <span class="text-[10px] font-bold text-slate-400">Kam</span>
                            <span class="text-[10px] font-bold text-slate-400">Jum</span>
                            <span class="text-[10px] font-bold text-slate-400">Sab</span>
                            <span class="text-[10px] font-bold text-slate-400">Min</span>
                        </div>

                        <div class="grid grid-cols-7 gap-1 text-center">
                            <template x-for="(cell, idx) in getCalendarDays(endCalYear, endCalMonth, (startDate && startDate > todayStr ? startDate : todayStr), origEnd)" :key="`ec-${idx}`">
                                <div class="h-7 w-7 mx-auto flex items-center justify-center">
                                    <template x-if="cell.day">
                                        <button type="button"
                                                @click.stop="selectDate('end', cell.dateStr)"
                                                :disabled="cell.isDisabled"
                                                class="h-7 w-7 flex items-center justify-center text-[11px] rounded-full transition-all"
                                                :class="{
                                                    'bg-[#0E4D3C] text-white font-bold shadow-xs scale-105': endDate === cell.dateStr && !cell.isDisabled,
                                                    'border-2 border-[#0E4D3C] text-[#0E4D3C] font-bold': cell.isToday && endDate !== cell.dateStr && !cell.isDisabled,
                                                    'text-slate-300 cursor-not-allowed pointer-events-none': cell.isDisabled,
                                                    'text-slate-700 hover:bg-slate-100 font-semibold cursor-pointer': !cell.isDisabled && endDate !== cell.dateStr && !cell.isToday
                                                }"
                                                x-text="cell.day">
                                        </button>
                                    </template>
                                </div>
                            </template>
                        </div>

                        <div class="mt-2.5 pt-2 border-t border-slate-100 flex items-center justify-between text-[10px] text-slate-500">
                            <span class="flex items-center gap-1.5">
                                <span class="inline-block w-2.5 h-2.5 rounded-full border-2 border-[#0E4D3C]/70"></span>
                                <span>Hari ini (<span x-text="todayDisplayIndo"></span>)</span>
                            </span>
                            <span class="font-bold text-[#0E4D3C]">Tanggal akhir</span>
                        </div>
                    </div>
                </div>
            </div>

            {{-- 3. Surat Permohonan Baru (Opsional) --}}
            <div class="space-y-1">
                <label class="block text-[10.5px] font-bold uppercase tracking-wider text-slate-600">
                    Surat Permohonan Baru (PDF) <span class="text-slate-400 font-medium normal-case">(Opsional)</span>
                </label>
                <div @click="$refs.changeSuratInput.click()"
                     class="flex items-center justify-between gap-2.5 rounded-xl border border-slate-200 bg-slate-50/70 hover:border-[#0E4D3C]/40 hover:bg-slate-50 px-3 py-2 cursor-pointer transition-colors">
                    <div class="min-w-0 flex items-center gap-2 text-xs">
                        <svg class="w-4 h-4 text-rose-600 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/>
                        </svg>
                        <template x-if="fileName">
                            <div class="min-w-0 flex items-center gap-1.5">
                                <span class="truncate font-semibold text-slate-800" x-text="fileName"></span>
                                <span class="font-mono text-[10px] text-slate-500 shrink-0" x-text="`(${fileSize})`"></span>
                            </div>
                        </template>
                        <span x-show="!fileName" class="text-[11px] text-slate-500 truncate">Kosongkan jika surat lama masih berlaku (maks. 2 MB)</span>
                    </div>

                    <div class="flex items-center gap-1.5 shrink-0">
                        <button type="button"
                                @click.stop="$refs.changeSuratInput.click()"
                                class="px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:bg-slate-100 text-slate-700 text-[11px] font-semibold cursor-pointer transition-colors">
                            <span x-text="fileName ? 'Ganti' : 'Pilih PDF'"></span>
                        </button>
                        <button type="button"
                                x-show="fileName"
                                x-cloak
                                @click.stop="clearSurat()"
                                class="p-1 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 cursor-pointer transition-colors"
                                title="Hapus file PDF">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                        </button>
                    </div>
                </div>
                <input type="file"
                       x-ref="changeSuratInput"
                       name="surat_peminjaman"
                       accept=".pdf,application/pdf"
                       @change="handleSuratSelect($event)"
                       class="hidden">
            </div>

            {{-- 4. Alasan Perubahan (Wajib) --}}
            <div class="space-y-1">
                <label class="block text-[10.5px] font-bold uppercase tracking-wider text-slate-600">
                    Alasan / Keterangan Perubahan <span class="text-rose-500">*</span>
                </label>
                <textarea name="change_reason"
                          x-model="reason"
                          rows="2"
                          required
                          maxlength="500"
                          placeholder="Contoh: Update materi video karena ada tambahan pemateri baru / Jadwal kegiatan bergeser..."
                          class="w-full px-3 py-2 bg-white border border-slate-300 rounded-xl text-slate-900 text-xs focus:outline-none focus:border-[#0E4D3C] focus:ring-1 focus:ring-[#0E4D3C] shadow-2xs transition-colors"></textarea>
            </div>

            {{-- Error Validasi Klien --}}
            <div x-show="clientError" x-cloak class="rounded-xl bg-rose-50 border border-rose-200 px-3 py-2 text-[11px] font-medium text-rose-700 flex items-start gap-1.5">
                <svg class="w-3.5 h-3.5 shrink-0 mt-0.5 text-rose-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                </svg>
                <span x-text="clientError"></span>
            </div>

            {{-- Tombol Aksi Seimbang (100% Serasi dengan Footer Drawer) --}}
            <div class="flex items-center gap-2.5 pt-1">
                <button type="submit"
                        :disabled="submitting"
                        class="flex-1 h-10 px-4 rounded-xl bg-[#0E4D3C] hover:bg-[#165641] disabled:opacity-60 text-white text-xs font-bold shadow-sm transition-all inline-flex items-center justify-center gap-1.5 select-none cursor-pointer active:scale-[0.98]">
                    <span x-text="submitting ? 'Mengirim Perubahan...' : 'Kirim Perubahan ke Admin'"></span>
                    <svg x-show="!submitting" class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M14 5l7 7m0 0l-7 7m7-7H3"/>
                    </svg>
                </button>
                <button type="button"
                        @click="resetForm()"
                        :disabled="submitting"
                        class="h-10 px-4 sm:px-5 rounded-xl border border-slate-200 bg-slate-100 hover:bg-slate-200 hover:border-slate-300 hover:text-slate-900 active:bg-slate-300/80 text-slate-700 text-xs font-bold transition-all inline-flex items-center justify-center cursor-pointer select-none active:scale-[0.98] shrink-0">
                    Batal
                </button>
            </div>

            <p class="text-[10.5px] text-slate-400 leading-snug text-center">
                @if($isApprovedOrLive)
                    Status akan kembali ke <strong class="text-slate-600">Menunggu Review Admin</strong> &amp; notifikasi otomatis dikirim ke admin.
                @else
                    Perubahan langsung diperbarui &amp; notifikasi otomatis dikirim ke admin.
                @endif
            </p>
        </form>
    </div>
@endif
