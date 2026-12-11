<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Doctor;
use App\Models\DoctorAuthorIdentity;
use App\Models\DoctorPrivateNote;
use App\Models\DoctorPrivateNoteTransfer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin-only, explicit transfer of historical private-note ownership.
 *
 * Contract:
 *  - ownership of a note is its AUTHOR IDENTITY, so a transfer rewrites
 *    only `author_identity_id`. `doctor_id` and `doctor_name` keep
 *    identifying the ORIGINAL author and are never touched;
 *  - nothing is ever transferred automatically — only a deliberate admin
 *    request carrying an explicit confirmation flag and a meaningful
 *    reason moves notes;
 *  - the append-only audit trail stores identifiers only (admin, source
 *    and destination identities, note ids, count, reason). Note CONTENT
 *    is never read by this controller, never written to the audit table
 *    and never appears in any response here;
 *  - a destination without a LIVE linked account is refused: sending
 *    notes to an identity no login can ever match would make them
 *    silently inaccessible, which is the opposite of a transfer.
 */
class PrivateNoteTransferController extends Controller
{
    /**
     * GET /api/private-note-transfers — the audit trail, newest first.
     *
     * Capped at 100 rows: this is an operational history view, not a
     * data export.
     */
    public function index(): JsonResponse
    {
        $transfers = DoctorPrivateNoteTransfer::query()
            ->with([
                'admin',
                'sourceIdentity.doctor',
                'destinationIdentity.doctor',
            ])
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(fn (DoctorPrivateNoteTransfer $transfer) => $this->formatTransfer($transfer))
            ->values();

        return response()->json(['data' => $transfers]);
    }

    /**
     * POST /api/private-note-transfers — execute one explicit transfer.
     *
     * Moves EVERY note the source doctor currently owns (all of its
     * assignments, including archived ones from departed logins) to the
     * destination doctor's live assignment.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_doctor_id' => ['required', 'integer', 'exists:doctors,id'],
            'destination_doctor_id' => [
                'required',
                'integer',
                'exists:doctors,id',
                'different:source_doctor_id',
            ],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            // Explicit confirmation: a request that merely forgets it
            // changes nothing, so an accidental or scripted call can
            // never move notes.
            'confirmed' => ['accepted'],
        ]);

        $reason = trim($validated['reason']);

        if (mb_strlen($reason) < 10) {
            throw ValidationException::withMessages([
                'reason' => ['The reason field must be at least 10 characters.'],
            ]);
        }

        $admin = $request->user();

        $result = DB::transaction(function () use ($validated, $reason, $admin) {
            $source = Doctor::query()
                ->lockForUpdate()
                ->findOrFail($validated['source_doctor_id']);

            $destination = Doctor::query()
                ->lockForUpdate()
                ->findOrFail($validated['destination_doctor_id']);

            if ($destination->user_id === null) {
                throw ValidationException::withMessages([
                    'destination_doctor_id' => [
                        'The destination doctor must have a linked account before it can receive notes.',
                    ],
                ]);
            }

            // EVERY assignment of the source doctor: the current one and
            // the archived ones (user_id nulled) that still own
            // historical notes.
            $sourceIdentityIds = DoctorAuthorIdentity::query()
                ->where('doctor_id', $source->id)
                ->pluck('id');

            // Ownership lives on the notes: read them BEFORE creating the
            // destination identity so a refused transfer has no side
            // effects at all.
            $notes = $sourceIdentityIds->isEmpty()
                ? collect()
                : DoctorPrivateNote::query()
                    ->whereIn('author_identity_id', $sourceIdentityIds)
                    ->lockForUpdate()
                    ->get(['id', 'author_identity_id']);

            if ($notes->isEmpty()) {
                throw ValidationException::withMessages([
                    'source_doctor_id' => [
                        'The source doctor has no private notes to transfer.',
                    ],
                ]);
            }

            // The destination's LIVE assignment — the only identity a
            // current login can ever match. Created on the spot for links
            // provisioned before identities existed; firstOrCreate keeps
            // it to exactly one row per assignment.
            $destinationIdentity = DoctorAuthorIdentity::query()->firstOrCreate([
                'doctor_id' => $destination->id,
                'user_id' => $destination->user_id,
            ]);

            // One audit row per source assignment the notes came from —
            // identifiers only, never content.
            $transfers = $notes
                ->groupBy('author_identity_id')
                ->map(fn ($group, $identityId) => DoctorPrivateNoteTransfer::create([
                    'admin_user_id' => $admin->id,
                    'source_author_identity_id' => (int) $identityId,
                    'destination_author_identity_id' => $destinationIdentity->id,
                    'note_ids' => $group->pluck('id')->values()->all(),
                    'note_count' => $group->count(),
                    'reason' => $reason,
                ]))
                ->values();

            DoctorPrivateNote::query()
                ->whereIn('id', $notes->pluck('id'))
                ->update(['author_identity_id' => $destinationIdentity->id]);

            return [
                'source' => $source,
                'destination' => $destination,
                'note_count' => $notes->count(),
                'transfers' => $transfers,
            ];
        });

        return response()->json([
            'message' => "Transferred {$result['note_count']} private note(s) successfully.",
            'data' => [
                'note_count' => $result['note_count'],
                'source' => [
                    'id' => $result['source']->id,
                    'name' => $result['source']->name,
                ],
                'destination' => [
                    'id' => $result['destination']->id,
                    'name' => $result['destination']->name,
                ],
                'reason' => $reason,
                'transfers' => $result['transfers']
                    ->map(fn (DoctorPrivateNoteTransfer $transfer) => $this->formatTransfer($transfer))
                    ->values(),
            ],
        ], 201);
    }

    /**
     * GET /api/doctors/{doctor}/private-note-summary
     *
     * Ownership count only — the response shape deliberately has no
     * content field, so the admin confirmation UI can say "N notes will
     * move" without ever seeing what they say.
     */
    public function doctorSummary(Doctor $doctor): JsonResponse
    {
        $noteCount = DoctorPrivateNote::query()
            ->whereHas('authorIdentity', fn ($query) => $query->where('doctor_id', $doctor->id))
            ->count();

        return response()->json([
            'data' => [
                'doctor_id' => $doctor->id,
                'doctor_name' => $doctor->name,
                'note_count' => $noteCount,
            ],
        ]);
    }

    /**
     * Identifier-only audit shape. `note_ids` are ids, `reason` is the
     * admin's justification — content is structurally absent because the
     * table and this formatter never touch it.
     */
    private function formatTransfer(DoctorPrivateNoteTransfer $transfer): array
    {
        $sourceIdentity = $transfer->sourceIdentity;
        $destinationIdentity = $transfer->destinationIdentity;

        return [
            'id' => $transfer->id,
            'admin' => [
                'id' => $transfer->admin_user_id,
                'name' => $transfer->admin?->name,
            ],
            'source_doctor' => $sourceIdentity?->doctor === null
                ? null
                : [
                    'id' => $sourceIdentity->doctor->id,
                    'name' => $sourceIdentity->doctor->name,
                ],
            'destination_doctor' => $destinationIdentity?->doctor === null
                ? null
                : [
                    'id' => $destinationIdentity->doctor->id,
                    'name' => $destinationIdentity->doctor->name,
                ],
            'source_author_identity_id' => $transfer->source_author_identity_id,
            'destination_author_identity_id' => $transfer->destination_author_identity_id,
            'note_ids' => $transfer->note_ids,
            'note_count' => $transfer->note_count,
            'reason' => $transfer->reason,
            'created_at' => $transfer->created_at?->toDateTimeString(),
        ];
    }
}
