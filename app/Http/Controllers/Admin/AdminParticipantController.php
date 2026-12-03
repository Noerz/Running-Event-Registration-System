<?php

namespace App\Http\Controllers\Admin;

use App\Enums\RegistrationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateParticipantRequest;
use App\Models\ActivityLog;
use App\Models\Event;
use App\Models\Participant;
use App\Models\RaceCategory;
use App\Services\ObjectStorage\Exceptions\FileNotFoundException;
use App\Services\PaymentProof\PaymentProofService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminParticipantController extends Controller
{
    public function index(Request $request): View
    {
        $participants = Participant::query()
            ->with(['raceCategory', 'payment'])
            ->when($request->filled('search'), function ($query) use ($request) {
                $search = '%'.$request->string('search')->trim().'%';

                $query->where(function ($q) use ($search) {
                    $q->where('full_name', 'like', $search)
                        ->orWhere('email', 'like', $search)
                        ->orWhere('phone', 'like', $search)
                        ->orWhere('registration_code', 'like', $search)
                        ->orWhere('bib_number', 'like', $search);
                });
            })
            ->when($request->filled('category'), fn ($query) => $query
                ->where('race_category_id', $request->integer('category')))
            ->when($request->filled('status'), fn ($query) => $query
                ->where('registration_status', $request->string('status')))
            ->orderByDesc('created_at')
            ->paginate(15)
            ->withQueryString();

        $filterCategories = RaceCategory::query()->with('event')->orderBy('event_id')->orderBy('distance')->get();

        return view('admin.participants.index', [
            'participants' => $participants,
            'filterCategories' => $filterCategories,
        ]);
    }

    public function bibs(Request $request): View
    {
        $filters = $request->only(['event_id', 'category_id', 'search']);
        $participants = $this->bibParticipantsQuery($filters)
            ->orderBy('race_category_id')
            ->orderBy('bib_number')
            ->paginate(25)
            ->withQueryString();

        return view('admin.participants.bibs', [
            'participants' => $participants,
            'events' => Event::query()->orderByDesc('event_date')->get(),
            'filterCategories' => RaceCategory::query()->with('event')->orderBy('event_id')->orderBy('distance')->get(),
        ]);
    }

    public function printBibs(Request $request): View|RedirectResponse
    {
        $validated = $request->validate([
            'all' => ['nullable', 'boolean'],
            'participant_ids' => ['sometimes', 'array', 'min:1', 'max:100'],
            'participant_ids.*' => ['integer', 'distinct', 'exists:participants,id'],
            'event_id' => ['nullable', 'integer', 'exists:events,id'],
            'category_id' => ['nullable', 'integer', 'exists:race_categories,id'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        if (! $request->boolean('all') && empty($validated['participant_ids'])) {
            return back()
                ->withErrors(['participant_ids' => 'Pilih minimal satu peserta untuk dicetak.'])
                ->withInput();
        }

        $query = $this->bibParticipantsQuery($validated);

        if (! $request->boolean('all')) {
            $query->whereIn('id', $validated['participant_ids']);
        }

        $participants = $query
            ->orderBy('race_category_id')
            ->orderBy('bib_number')
            ->get();

        if ($participants->isEmpty()) {
            return back()
                ->withErrors(['participant_ids' => 'Tidak ada peserta dengan BIB yang cocok untuk dicetak.'])
                ->withInput();
        }

        return view('admin.participants.bib-print', [
            'participants' => $participants,
        ]);
    }

    /**
     * Query untuk peserta terkonfirmasi yang sudah memiliki nomor BIB.
     *
     * @param  array{event_id?: mixed, category_id?: mixed, search?: mixed}  $filters
     */
    private function bibParticipantsQuery(array $filters): Builder
    {
        return Participant::query()
            ->with(['event', 'raceCategory'])
            ->where('registration_status', RegistrationStatus::Confirmed->value)
            ->whereNotNull('bib_number')
            ->when(filled($filters['event_id'] ?? null), fn (Builder $query) => $query
                ->where('event_id', $filters['event_id']))
            ->when(filled($filters['category_id'] ?? null), fn (Builder $query) => $query
                ->where('race_category_id', $filters['category_id']))
            ->when(filled($filters['search'] ?? null), function (Builder $query) use ($filters) {
                $search = '%'.trim((string) $filters['search']).'%';

                $query->where(function (Builder $searchQuery) use ($search) {
                    $searchQuery->where('full_name', 'like', $search)
                        ->orWhere('bib_number', 'like', $search)
                        ->orWhere('registration_code', 'like', $search);
                });
            });
    }

    public function show(Participant $participant): View
    {
        $participant->load(['event', 'raceCategory', 'payment.verifiedBy']);

        return view('admin.participants.show', ['participant' => $participant]);
    }

    public function edit(Participant $participant): View
    {
        $participant->load(['event', 'raceCategory']);

        return view('admin.participants.edit', [
            'participant' => $participant,
        ]);
    }

    public function update(UpdateParticipantRequest $request, Participant $participant): RedirectResponse
    {
        $data = $request->validated();
        $data['age'] = Carbon::parse($data['birth_date'])->age;

        $participant->update($data);

        ActivityLog::record(
            action: 'participant_updated',
            subject: $participant,
            adminId: $request->user()->getKey(),
            description: "Data peserta {$participant->registration_code} diperbarui oleh {$request->user()->name}.",
        );

        return redirect()
            ->route('admin.participants.show', $participant)
            ->with('success', 'Data peserta berhasil diperbarui.');
    }

    /**
     * Menampilkan/mengunduh bukti pembayaran dari storage privat (bukan public).
     */
    public function paymentProof(Request $request, Participant $participant, PaymentProofService $proofs): StreamedResponse
    {
        abort_unless($participant->payment?->payment_proof, 404);

        $path = $participant->payment->payment_proof;
        $disk = $proofs->diskForPayment($participant->payment);

        try {
            return $request->boolean('inline')
                ? $proofs->response($path, $disk)
                : $proofs->download($path, null, $disk);
        } catch (FileNotFoundException) {
            abort(404, 'File bukti pembayaran tidak ditemukan pada storage.');
        }
    }

    public function destroy(Request $request, Participant $participant, PaymentProofService $proofs): RedirectResponse
    {
        $code = $participant->registration_code;
        $name = $participant->full_name;

        if ($participant->payment) {
            $proofs->delete($participant->payment);
        }

        $participant->delete();

        ActivityLog::record(
            action: 'participant_deleted',
            subject: null,
            adminId: $request->user()?->getKey(),
            description: "Data peserta {$code} ({$name}) dihapus oleh {$request->user()?->name}.",
        );

        return redirect()
            ->route('admin.participants.index')
            ->with('success', "Peserta {$name} ({$code}) berhasil dihapus.");
    }
}
