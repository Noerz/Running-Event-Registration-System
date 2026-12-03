@extends('layouts.admin')

@section('title', 'Cetak Kartu BIB')
@section('page-title', 'Cetak Kartu BIB')

@section('content')
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="font-display text-2xl font-extrabold uppercase tracking-tight text-slate-900">Cetak Kartu BIB</h1>
            <p class="mt-1 text-sm text-slate-500">Pilih satu atau beberapa peserta, atau cetak semua hasil filter. Hanya peserta terkonfirmasi yang memiliki BIB ditampilkan.</p>
        </div>
        <a href="{{ route('admin.participants.index') }}" class="btn-outline">Kembali ke Peserta</a>
    </div>

    <form method="GET" action="{{ route('admin.participants.bibs') }}" class="mt-6 border border-slate-200 bg-white p-4 sm:p-5">
        <div class="grid gap-3 md:grid-cols-[1fr_1fr_1fr_auto]">
            <input type="search" name="search" value="{{ request('search') }}" placeholder="Cari nama, nomor BIB, atau kode registrasi"
                aria-label="Cari peserta BIB" class="field-control">
            <select name="event_id" aria-label="Filter event" class="field-control">
                <option value="">Semua Event</option>
                @foreach ($events as $event)
                    <option value="{{ $event->id }}" @selected(request('event_id') == $event->id)>{{ $event->name }}</option>
                @endforeach
            </select>
            <select name="category_id" aria-label="Filter kategori lomba" class="field-control">
                <option value="">Semua Kategori</option>
                @foreach ($filterCategories as $category)
                    <option value="{{ $category->id }}" @selected(request('category_id') == $category->id)>
                        {{ $category->event?->name ? $category->event->name.' — ' : '' }}{{ $category->name }} ({{ $category->code }})
                    </option>
                @endforeach
            </select>
            <button type="submit" class="btn-primary">Filter</button>
        </div>
    </form>

    <form id="bib-bulk-form" method="POST" action="{{ route('admin.participants.bibs.print') }}"
        class="mt-6 flex flex-wrap items-center justify-between gap-3 border border-slate-200 bg-white p-4">
        @csrf
        <input type="hidden" name="event_id" value="{{ request('event_id') }}">
        <input type="hidden" name="category_id" value="{{ request('category_id') }}">
        <input type="hidden" name="search" value="{{ request('search') }}">
        <p class="text-sm text-slate-600"><span id="bib-selected-count">0</span> peserta dipilih</p>
        <div class="flex flex-wrap gap-2">
            <button id="bib-selected-submit" type="submit" class="btn-outline" disabled>Cetak pilihan</button>
            <button type="submit" name="all" value="1" class="btn-primary">Cetak semua hasil filter</button>
        </div>
    </form>

    <div class="mt-4 overflow-hidden border border-slate-200 bg-white">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="w-12 px-4 py-3"><span class="sr-only">Pilih</span></th>
                        <th class="px-4 py-3">Nomor BIB</th>
                        <th class="px-4 py-3">Nama Peserta</th>
                        <th class="px-4 py-3">Event / Kategori</th>
                        <th class="px-4 py-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($participants as $participant)
                        <tr>
                            <td class="px-4 py-3">
                                <input type="checkbox" name="participant_ids[]" value="{{ $participant->id }}"
                                    form="bib-bulk-form" aria-label="Pilih {{ $participant->full_name }}"
                                    class="bib-participant-checkbox h-4 w-4 rounded border-slate-300 text-primary-700 focus:ring-primary-600">
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 font-mono font-bold text-slate-900">{{ $participant->bib_number }}</td>
                            <td class="px-4 py-3 font-semibold text-slate-800">{{ $participant->full_name }}</td>
                            <td class="px-4 py-3 text-slate-600">
                                {{ $participant->event?->name ?? '—' }}<br>
                                <span class="text-xs">{{ $participant->raceCategory?->name ?? '—' }}</span>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3 text-right">
                                <form method="POST" action="{{ route('admin.participants.bibs.print') }}" class="inline">
                                    @csrf
                                    <input type="hidden" name="participant_ids[]" value="{{ $participant->id }}">
                                    <button type="submit" class="inline-flex min-h-9 items-center rounded-sm bg-primary-50 px-3 py-1.5 text-xs font-semibold text-primary-700 hover:bg-primary-100">
                                        Cetak satu
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-6 py-12 text-center text-sm text-slate-500">
                                Belum ada peserta dengan BIB yang sesuai filter.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($participants->hasPages())
            <div class="border-t border-slate-200 px-4 py-3">
                {{ $participants->links() }}
            </div>
        @endif
    </div>
@endsection

@push('scripts')
    <script>
        (() => {
            const checkboxes = document.querySelectorAll('.bib-participant-checkbox');
            const count = document.getElementById('bib-selected-count');
            const submit = document.getElementById('bib-selected-submit');

            const updateSelection = () => {
                const selected = [...checkboxes].filter((checkbox) => checkbox.checked).length;
                count.textContent = selected;
                submit.disabled = selected === 0;
            };

            checkboxes.forEach((checkbox) => checkbox.addEventListener('change', updateSelection));
            updateSelection();
        })();
    </script>
@endpush
