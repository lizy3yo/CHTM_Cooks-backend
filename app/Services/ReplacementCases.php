<?php

namespace App\Services;

use App\Models\BorrowRequest;
use App\Models\InventoryItem;
use App\Models\Notification;
use App\Models\ReplacementObligation;
use App\Models\ReplacementObligationEvent;
use App\Models\User;
use App\Models\WalkInTransaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replacement cases: a student's missing or damaged equipment that must be
 * replaced. The student brings back `ratio` pieces for each piece lost or
 * broken (1:3 unless staff change it). Each case keeps the equipment's price
 * from when it opened, like the Deed of Donation records each item's value,
 * and a history of every step naming who took it.
 */
class ReplacementCases
{
    /** False until the ratio/price migration has run. */
    public static function ready(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasTable('replacement_obligation_events');
    }

    /**
     * Open a case. `$attrs` are the obligation columns with `quantity` = pieces
     * lost or broken; the ratio, what is owed and the price are filled in here.
     */
    public static function open(array $attrs, ?User $user): ReplacementObligation
    {
        if (!self::ready()) {
            return ReplacementObligation::create($attrs);
        }

        $ratio = ReplacementObligation::DEFAULT_RATIO;
        $price = $attrs['item_id'] ?? null
            ? InventoryItem::withTrashed()->whereKey($attrs['item_id'])->value('unit_price')
            : null;

        $ob = ReplacementObligation::create(array_merge($attrs, [
            'ratio' => $ratio,
            'amount' => (int) $attrs['quantity'] * $ratio,
            'unit_price' => $price !== null ? (float) $price : null,
        ]));

        self::log($ob, 'opened', $user, [
            'quantity' => (int) $ob->quantity,
            'unit_price' => $ob->unit_price,
            'new_value' => (string) $ratio,
            'note' => $attrs['incident_notes'] ?? null,
        ]);

        return $ob;
    }

    /** Record one step of a case. */
    public static function log(ReplacementObligation $ob, string $type, ?User $user, array $data = []): ?ReplacementObligationEvent
    {
        if (!self::ready()) {
            return null;
        }
        return ReplacementObligationEvent::create(array_merge([
            'obligation_id' => $ob->id,
            'type' => $type,
            'actor_id' => $user?->id,
            'actor_name' => $user ? (trim("{$user->first_name} {$user->last_name}") ?: $user->email) : null,
            'actor_role' => $user?->role,
            'created_at' => Carbon::now(),
        ], $data));
    }

    /**
     * Who may follow up on a case: the custodian, admin and superadmin for
     * every case; an instructor only for cases from their own classes (and
     * walk-ins they lent or that name one of their classes).
     */
    public static function canFollowUp(?User $user, ReplacementObligation $ob): bool
    {
        if (!$user) return false;
        if (in_array($user->role, ['custodian', 'admin', 'superadmin'], true)) return true;
        if ($user->role !== 'instructor') return false;

        if ($ob->isWalkIn()) {
            return \App\Http\Controllers\WalkInTransactionController::scopeForViewer(WalkInTransaction::query(), $user)
                ->whereKey($ob->walk_in_transaction_id)->exists();
        }

        $req = BorrowRequest::find($ob->borrow_request_id);
        if (!$req) return false;
        if ((string) $req->instructor_id === (string) $user->id) return true;
        return $req->class_code_id && DB::table('class_code_instructor')
            ->where('user_id', $user->id)
            ->where('class_code_id', $req->class_code_id)
            ->exists();
    }

    /** Ids of the requests an instructor follows (own or taught classes). */
    public static function instructorRequestIds(User $user)
    {
        $classIds = DB::table('class_code_instructor')->where('user_id', $user->id)->pluck('class_code_id');
        return BorrowRequest::query()
            ->where(fn ($q) => $q->where('instructor_id', $user->id)->orWhereIn('class_code_id', $classIds))
            ->select('id');
    }

    /** Limits a case query to what an instructor follows: their requests and walk-ins. */
    public static function scopeForInstructor($query, User $user)
    {
        $walkIns = \App\Http\Controllers\WalkInTransactionController::scopeForViewer(WalkInTransaction::query(), $user)->select('id');
        return $query->where(fn ($q) => $q->whereIn('borrow_request_id', self::instructorRequestIds($user))
            ->orWhereIn('walk_in_transaction_id', $walkIns));
    }

    /** A short reference for pieces received, like a donation receipt: RPL-2026-0001. */
    public static function newReceiptReference(): string
    {
        $year = Carbon::now()->year;
        $prefix = "RPL-{$year}-";
        $last = ReplacementObligationEvent::where('reference', 'like', $prefix . '%')->orderByDesc('id')->value('reference');
        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;
        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Ping the student: an app notification plus a school email, with the
     * staff member's own words.
     */
    public static function ping(ReplacementObligation $ob, User $actor, string $message): void
    {
        $student = $ob->student_id ? User::find($ob->student_id) : null;
        if (!$student) return;

        $code = $ob->sourceCode() ?? '';
        $actorName = trim("{$actor->first_name} {$actor->last_name}") ?: 'The lab';
        $owed = max(0, (int) $ob->amount - (int) $ob->amount_paid);
        $title = 'Reminder: equipment to replace';

        Notification::create([
            'user_id' => $student->id,
            'audience_role' => 'student',
            'type' => 'borrow_request_reminder',
            'title' => $title,
            'message' => $message,
            'link' => '/student/dashboard',
            'borrow_request_id' => $ob->borrow_request_id,
            'metadata' => [
                'requestCode' => $code,
                'event' => 'replacement_ping',
                'obligationId' => (string) $ob->id,
                'actorId' => $actor->id,
                'performedBy' => $actorName,
            ],
            'is_read' => false,
        ]);

        // Sample students loaded for the reports never signed in; their
        // addresses belong to real people, so they get no email.
        if ($student->email && $student->last_login) {
            $first = $student->first_name ?? 'Student';
            $item = "{$ob->item_name} (bring {$owed} more)";
            dispatch(function () use ($student, $first, $title, $message, $code, $actorName, $item) {
                EmailService::sendBorrowRequestLifecycleEmail([
                    'to' => $student->email,
                    'firstName' => $first,
                    'title' => $title,
                    'summary' => "{$actorName} sent you a reminder about equipment you need to replace.",
                    'requestCode' => $code,
                    'statusLabel' => 'Replacement owed',
                    'roleLabel' => 'Student Portal',
                    'ctaPath' => '/student/dashboard',
                    'items' => [$item],
                    'notes' => $message,
                    'qrRawValue' => null,
                    'qrCaption' => null,
                ]);
            })->afterResponse();
        }
    }
}
