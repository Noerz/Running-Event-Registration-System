<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cetak Kartu BIB — {{ config('app.name') }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; background: #e2e8f0; color: #0f172a; font-family: Arial, Helvetica, sans-serif; }
        .toolbar { position: sticky; top: 0; z-index: 1; display: flex; justify-content: center; gap: 12px; padding: 14px; background: #fff; border-bottom: 1px solid #cbd5e1; }
        .toolbar button, .toolbar a { border: 0; border-radius: 4px; padding: 10px 16px; background: #c90000; color: #fff; font-size: 14px; font-weight: 700; text-decoration: none; cursor: pointer; }
        .toolbar a { background: #475569; }
        .sheet { display: flex; flex-direction: column; align-items: center; gap: 8mm; padding: 12mm; }
        .bib-card { position: relative; display: grid; grid-template-rows: 19% 62% 19%; width: 200mm; height: 140mm; overflow: hidden; border: 0.8mm solid #d5d9df; border-radius: 3mm; background: #fff; box-shadow: 0 2mm 6mm rgb(15 23 42 / 14%); text-align: center; break-inside: avoid; page-break-inside: avoid; }
        .bib-header { position: relative; display: flex; align-items: center; justify-content: center; gap: 6mm; overflow: hidden; background: linear-gradient(110deg, #c90000 0%, #f10b0b 58%, #ff3b22 100%); color: #fff; padding: 2mm 8mm; }
        .bib-header::after { position: absolute; right: -5mm; bottom: -16mm; width: 70mm; height: 42mm; border: 0.8mm solid rgb(255 255 255 / 20%); border-radius: 50%; content: ''; transform: rotate(-20deg); }
        .header-event { max-width: 78%; overflow: hidden; font-size: 24pt; font-weight: 900; line-height: 1; text-overflow: ellipsis; text-transform: uppercase; white-space: nowrap; }
        .brand-logo { z-index: 1; width: 34mm; height: 20mm; flex: 0 0 auto; object-fit: cover; object-position: center; filter: invert(1); mix-blend-mode: screen; }
        .bib-main { position: relative; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; background-color: #fff; background-image: radial-gradient(circle at 9% 50%, rgb(239 68 68 / 8%) 0 1px, transparent 1.5px), radial-gradient(circle at 91% 50%, rgb(239 68 68 / 8%) 0 1px, transparent 1.5px), repeating-linear-gradient(135deg, transparent 0 17px, rgb(220 38 38 / 2.5%) 18px 20px, transparent 21px 38px); background-size: 8px 8px, 8px 8px, auto; padding: 4mm 10mm; }
        .bib-main::before { position: absolute; inset: 0; background: url('{{ asset('images/logo-160.png') }}') center / 58mm auto no-repeat; content: ''; opacity: 0.045; }
        .bib-overline { z-index: 1; margin-bottom: 2mm; color: #9f1239; font-size: 12pt; font-weight: 800; letter-spacing: 3px; text-transform: uppercase; }
        .bib-number { z-index: 1; max-width: 100%; color: #09090b; font-size: 112pt; font-style: italic; font-weight: 1000; letter-spacing: -4px; line-height: 0.95; overflow-wrap: anywhere; text-shadow: 0.7mm 0.7mm 0 #e5e7eb; }
        .bib-footer { position: relative; display: flex; align-items: center; justify-content: space-between; gap: 6mm; overflow: hidden; background: linear-gradient(110deg, #c90000, #a90000); color: #fff; padding: 3mm 14mm; text-align: left; }
        .bib-footer::before { position: absolute; top: 0; left: 0; width: 4mm; height: 100%; background: #ff8a00; content: ''; }
        .category-name { min-width: 0; flex: 1; overflow: hidden; font-size: 25pt; font-weight: 900; line-height: 1; text-overflow: ellipsis; text-transform: uppercase; white-space: nowrap; }
        .category-distance { flex: 0 0 auto; border: 0.5mm solid rgb(255 255 255 / 75%); border-radius: 2mm; padding: 2mm 5mm; font-size: 21pt; font-weight: 900; line-height: 1; text-transform: uppercase; }
        @media print {
            @page { size: A5 landscape; margin: 4mm; }
            body { background: #fff; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
            .toolbar { display: none; }
            .sheet { display: block; padding: 0; }
            .bib-card { width: 200mm; height: 140mm; margin: 0 auto; box-shadow: none; page-break-after: always; }
            .bib-card:last-child { page-break-after: auto; }
        }
        @media screen and (max-width: 700px) {
            .sheet { padding: 8mm 4mm; }
            .bib-card { width: min(200mm, 100%); height: auto; aspect-ratio: 10 / 7; margin: 0 auto; }
        }
    </style>
</head>
<body>
    <nav class="toolbar">
        <button type="button" onclick="window.print()">Cetak {{ $participants->count() }} Kartu</button>
        <a href="{{ route('admin.participants.bibs') }}">Kembali ke daftar</a>
    </nav>

    <main class="sheet">
        @foreach ($participants as $participant)
            <article class="bib-card">
                <header class="bib-header">
                    <div class="header-event">KATAR FUN RUN</div>
                    <img class="brand-logo" src="{{ asset('images/logo-160.png') }}" alt="Logo Katar Fun Run">
                </header>

                <div class="bib-main">
                    <span class="bib-overline">YOUR RACE NUMBER</span>
                    <div class="bib-number">{{ $participant->bib_number }}</div>
                </div>

                <footer class="bib-footer">
                    <span class="category-name">{{ $participant->raceCategory?->name ?? 'Peserta' }}</span>
                    <span class="category-distance">{{ $participant->raceCategory?->formattedDistance() ?? '' }}</span>
                </footer>
            </article>
        @endforeach
    </main>
</body>
</html>
