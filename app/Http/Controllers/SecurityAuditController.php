<?php

namespace App\Http\Controllers;

use App\Helpers\ClientIp;
use App\Models\User;
use App\Services\SecurityScan;
use App\Services\SystemSettings;
use App\Services\UserSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Superadmin Security and Audit pages, plus the borrowing policy that
 * Transactions reads.
 */
class SecurityAuditController extends Controller
{
    // ─── Security settings ──────────────────────────────────────────────────

    public function getSecuritySettings()
    {
        $settings = SystemSettings::get(SystemSettings::SECURITY);
        return response()->json($settings['value'] + ['updatedAt' => $settings['updatedAt']]);
    }

    public function updateSecuritySettings(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'blockedIPs' => 'sometimes|array|max:500',
            'blockedIPs.*' => ['string', 'max:18', 'regex:/^(\d{1,3}\.){3}\d{1,3}(\/\d{1,2})?$/'],
            'require2FA' => 'sometimes|boolean',
            'sessionTimeoutMinutes' => 'sometimes|integer|min:5|max:1440',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'Invalid inputs', 'details' => $validator->errors()], 400);
        }

        $data = $validator->validated();
        if (isset($data['blockedIPs'])) {
            $data['blockedIPs'] = array_values(array_unique(array_map('trim', $data['blockedIPs'])));

            // Never let a superadmin lock themselves out of this page.
            $own = ClientIp::of($request);
            foreach ($data['blockedIPs'] as $rule) {
                if ($own && ClientIp::matches($own, $rule)) {
                    return response()->json([
                        'error' => "{$rule} includes your own address ({$own}). Remove it, or you would lose access.",
                    ], 422);
                }
            }
        }

        $saved = SystemSettings::put(SystemSettings::SECURITY, $data, Auth::id());
        return response()->json($saved['value'] + ['updatedAt' => $saved['updatedAt']]);
    }

    // ─── Sessions ───────────────────────────────────────────────────────────

    /**
     * Live sessions, one per user (most recent activity): where they signed
     * in from, and when they last used the app.
     */
    public function getSessions()
    {
        return response()->json([
            'idleTimeoutMinutes' => UserSessions::idleTimeoutMinutes(),
            'sessions' => UserSessions::active()->map(fn ($r) => [
                'userId' => (string) $r->user_id,
                'ipAddress' => $r->ip_address,
                'userAgent' => $r->user_agent,
                'signedInAt' => Carbon::parse($r->created_at)->toIso8601String(),
                'lastActivityAt' => Carbon::parse($r->last_activity_at)->toIso8601String(),
                'keepSignedIn' => (bool) $r->remember,
            ])->values(),
        ]);
    }

    /** Force Logout: ends every session of the user, on every device. */
    public function revokeSessions(string $userId)
    {
        $user = User::find($userId);
        if (!$user) {
            return response()->json(['error' => 'User not found'], 404);
        }
        if ((int) $user->id === (int) Auth::id()) {
            return response()->json(['error' => 'Use Sign out to end your own session.'], 422);
        }

        UserSessions::revokeAll($user, 'forced_by_admin');
        return response()->json(['success' => true]);
    }

    // ─── Security audit ─────────────────────────────────────────────────────

    /** The latest "Run Security Audit" report (null before the first run). */
    public function getAuditReport()
    {
        return response()->json(['report' => SecurityScan::last()]);
    }

    public function runAuditReport()
    {
        $user = Auth::user();
        $name = $user ? trim("{$user->first_name} {$user->last_name}") : null;
        return response()->json(['report' => SecurityScan::run(Auth::id(), $name)]);
    }

    // ─── Failed sign-ins ────────────────────────────────────────────────────

    public function getFailedLogins(Request $request)
    {
        $limit = min(max((int) $request->query('limit', 200), 1), 500);
        $rows = DB::table('failed_login_attempts')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'failedLogins' => $rows->map(fn ($r) => [
                'id' => (string) $r->id,
                'timestamp' => Carbon::parse($r->occurred_at)->toIso8601String(),
                'ip' => $r->ip ?: 'unknown',
                'attemptedUser' => $r->email ?: 'unknown',
                'reason' => $r->reason,
            ])->values(),
        ]);
    }

    public function clearFailedLogins()
    {
        DB::table('failed_login_attempts')->delete();
        return response()->json(['success' => true]);
    }

    // ─── Audit trails ───────────────────────────────────────────────────────

    public function getAuthEvents(Request $request)
    {
        [$page, $limit] = $this->paging($request, 500);
        $query = DB::table('auth_audit_events as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->when($request->query('userId'), fn ($q, $id) => $q->where('e.user_id', $id));

        $total = (clone $query)->count();
        $rows = $query
            ->orderByDesc('e.occurred_at')->orderByDesc('e.id')
            ->offset(($page - 1) * $limit)->limit($limit)
            ->get(['e.*', 'u.profile_photo_url']);

        return response()->json([
            'events' => $rows->map(fn ($r) => [
                'id' => (string) $r->id,
                'action' => $r->action,
                'userId' => $r->user_id ? (string) $r->user_id : '',
                'userName' => $r->user_name ?? '',
                'userRole' => $r->user_role ?? '',
                'email' => $r->email ?? '',
                'ipAddress' => $r->ip_address,
                'userProfilePhotoUrl' => $r->profile_photo_url,
                'occurredAt' => Carbon::parse($r->occurred_at)->toIso8601String(),
            ])->values(),
            ...$this->pageInfo($total, $page, $limit),
        ]);
    }

    public function getRequestEvents(Request $request)
    {
        [$page, $limit] = $this->paging($request, 1000);
        $query = DB::table('request_audit_events as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->when($request->query('userId'), fn ($q, $id) => $q->where('e.user_id', $id));

        $total = (clone $query)->count();
        $rows = $query
            ->orderByDesc('e.occurred_at')->orderByDesc('e.id')
            ->offset(($page - 1) * $limit)->limit($limit)
            ->get(['e.*', 'u.profile_photo_url']);

        return response()->json([
            'events' => $rows->map(fn ($r) => [
                'requestId' => $r->request_id,
                'userId' => $r->user_id ? (string) $r->user_id : null,
                'userRole' => $r->user_role,
                'userName' => $r->user_name,
                'userProfilePhotoUrl' => $r->profile_photo_url,
                'method' => $r->method,
                'path' => $r->path,
                'statusCode' => (int) $r->status_code,
                'responseTimeMs' => (int) $r->response_time_ms,
                'ipAddress' => $r->ip_address,
                'userAgent' => $r->user_agent,
                'timestamp' => Carbon::parse($r->occurred_at)->toIso8601String(),
            ])->values(),
            ...$this->pageInfo($total, $page, $limit),
        ]);
    }

    // ─── Borrowing policy ───────────────────────────────────────────────────

    public function getBorrowSettings()
    {
        $settings = SystemSettings::get(SystemSettings::BORROWING);
        return response()->json(['id' => SystemSettings::BORROWING] + $settings['value'] + [
            'updatedAt' => $settings['updatedAt'],
            // Confidential requests live in each browser; Transactions drops
            // the ones logged before the last reset.
            'dataResetAt' => SystemSettings::get(SystemSettings::DATA)['value']['resetAt'],
        ]);
    }

    public function updateBorrowSettings(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'maxStandardDays' => 'sometimes|integer|min:1|max:365',
            'maxAdvanceDays' => 'sometimes|integer|min:0|max:365',
            'allowExtendedBorrowing' => 'sometimes|boolean',
            'maxExtendedDays' => 'sometimes|integer|min:1|max:365',
            'requireExtendedJustification' => 'sometimes|boolean',
            'requireExtendedApproval' => 'sometimes|boolean',
            'maxExtendedItemsPerStudent' => 'sometimes|integer|min:0|max:1000',
            'allowedExtendedReasons' => 'sometimes|array|max:50',
            'allowedExtendedReasons.*' => 'string|max:200',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'Invalid inputs', 'details' => $validator->errors()], 400);
        }

        $saved = SystemSettings::put(SystemSettings::BORROWING, $validator->validated(), Auth::id());
        return response()->json([
            'settings' => ['id' => SystemSettings::BORROWING] + $saved['value'] + ['updatedAt' => $saved['updatedAt']],
        ]);
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: int} */
    private function paging(Request $request, int $maxLimit): array
    {
        $limit = min(max((int) $request->query('limit', 100), 1), $maxLimit);
        $page = max((int) $request->query('page', 1), 1);
        return [$page, $limit];
    }

    private function pageInfo(int $total, int $page, int $limit): array
    {
        return ['total' => $total, 'page' => $page, 'limit' => $limit, 'pages' => (int) ceil($total / $limit)];
    }
}
