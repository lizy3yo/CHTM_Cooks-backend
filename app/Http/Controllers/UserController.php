<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Services\StorageService;
use Carbon\Carbon;
use App\Services\ChangeSignatures;
use App\Services\StreamService;

class UserController extends Controller
{
    /**
     * @param User $u
     * @return array
     */
    private function transformUser($u)
    {
        return [
            'id' => (string) $u->id,
            'email' => $u->email,
            'role' => $u->role,
            'firstName' => $u->first_name,
            'lastName' => $u->last_name,
            'profilePhotoUrl' => $u->profile_photo_url,
            'isActive' => (bool) $u->is_active,
            'emailVerified' => (bool) $u->email_verified,
            'createdAt' => $u->created_at->toIso8601String(),
            'lastLogin' => $u->last_login ? $u->last_login->toIso8601String() : null,
            'yearLevel' => $u->year_level,
            'block' => $u->block,
            'studentNumber' => $u->student_number,
            'middleName' => $u->middle_name,
            'nameSuffix' => $u->name_suffix,
            'program' => $u->program,
            'enrollmentStatus' => $u->enrollment_status,
            'mustChangePassword' => (bool) $u->must_change_password,
        ];
    }

    // ==========================================
    // USER MANAGEMENT CRUD (SUPERADMIN)
    // ==========================================

    /**
     * What the person reading may see of other accounts.
     *
     * Superadmin and admin see everyone. An instructor sees only the students
     * enrolled in the classes they teach. A custodian sees the people their
     * pages pick from: students (walk-ins, history), instructors and custodians
     * (report filters) and the superadmin (walk-in requester); never admins.
     */
    private function scopeVisibleUsers($query, User $viewer)
    {
        if ($viewer->role === 'instructor') {
            $query->where('role', 'student')->whereIn('id', DB::table('class_code_student')
                ->whereIn('class_code_id', DB::table('class_code_instructor')->where('user_id', $viewer->id)->select('class_code_id'))
                ->select('user_id'));
        } elseif ($viewer->role === 'custodian') {
            $query->whereIn('role', ['student', 'instructor', 'custodian', 'superadmin']);
        } elseif (!in_array($viewer->role, ['superadmin', 'admin'], true)) {
            $query->whereRaw('1 = 0');
        }
        return $query;
    }

    /** The directory fields instructors and custodians need; no sign-in or account state. */
    private function transformUserLimited(User $u): array
    {
        return [
            'id' => (string) $u->id,
            'email' => $u->email,
            'role' => $u->role,
            'firstName' => $u->first_name,
            'lastName' => $u->last_name,
            'middleName' => $u->middle_name,
            'nameSuffix' => $u->name_suffix,
            'profilePhotoUrl' => $u->profile_photo_url,
            'isActive' => (bool) $u->is_active,
            'yearLevel' => $u->year_level,
            'block' => $u->block,
            'studentNumber' => $u->student_number,
            'program' => $u->program,
        ];
    }

    private function present(User $u, User $viewer): array
    {
        return in_array($viewer->role, ['superadmin', 'admin'], true)
            ? $this->transformUser($u)
            : $this->transformUserLimited($u);
    }

    public function getAll(Request $request)
    {
        $viewer = auth()->user();
        $query = $this->scopeVisibleUsers(User::query(), $viewer);

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }

        if ($request->filled('search')) {
            $searchVal = trim((string) $request->search);
            $like = '%' . mb_strtolower($searchVal) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(email) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(first_name) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(last_name) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(student_number) LIKE ?', [$like]);
            });
        }

        $total = $query->count();
        $limit = max(1, $request->integer('limit', 50));
        $page = $request->integer('page', 1);
        $totalPages = max(1, ceil($total / $limit));

        $users = $query->orderBy('first_name')
                       ->skip(($page - 1) * $limit)
                       ->take($limit)
                       ->get();

        return response()->json([
            'users' => $users->map(fn(User $u) => $this->present($u, $viewer)),
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'totalPages' => $totalPages
            ],
            // Everyone the viewer may see, by role (not just this page), for the dashboard.
            'roleCounts' => $this->scopeVisibleUsers(User::query(), $viewer)->selectRaw('role, COUNT(*) as n')->groupBy('role')->pluck('n', 'role')->map(fn ($n) => (int) $n),
        ]);
    }

    public function getById($id)
    {
        $viewer = auth()->user();
        $u = $this->scopeVisibleUsers(User::query(), $viewer)->find($id);
        if (!$u) {
            // Someone the viewer may not see is reported the same as no one.
            return response()->json(['error' => 'User not found'], 404);
        }
        return response()->json([
            'user' => $this->present($u, $viewer)
        ]);
    }

    public function create(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|unique:users,email',
            // Same rule as changePassword; the person replaces it at first sign-in.
            'password' => ['required', 'string', Password::min(8)->mixedCase()->numbers()->symbols()],
            'role' => 'required|in:student,custodian,instructor,superadmin,admin',
            'firstName' => 'required|string|max:100',
            'lastName' => 'required|string|max:100',
            'yearLevel' => 'nullable|string',
            'block' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user = User::create([
            'email' => strtolower(trim($request->email)),
            'password' => Hash::make($request->password),
            'role' => $request->role,
            'first_name' => $request->firstName,
            'last_name' => $request->lastName,
            'is_active' => true,
            'email_verified' => true, // Admin-created accounts are pre-verified
            'year_level' => $request->yearLevel,
            'block' => $request->block,
            'trust_score' => 100,
            'must_change_password' => true,
        ]);

        return response()->json([
            'user' => $this->transformUser($user)
        ], 201);
    }

    public function update(Request $request)
    {
        $userId = $request->query('userId');
        if (!$userId) {
            return response()->json(['error' => 'User ID is required'], 400);
        }

        $u = User::find($userId);
        if (!$u) {
            return response()->json(['error' => 'User not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'firstName' => 'sometimes|required|string|max:100',
            'lastName' => 'sometimes|required|string|max:100',
            'isActive' => 'sometimes|boolean',
            'role' => 'sometimes|required|in:student,custodian,instructor,superadmin,admin',
            'yearLevel' => 'nullable|string',
            'block' => 'nullable|string',
            'middleName' => 'nullable|string|max:100',
            'studentNumber' => 'nullable|string|max:20|unique:users,student_number,' . $u->id,
            'program' => 'nullable|string|in:BSHM,BSTM',
            'enrollmentStatus' => 'nullable|string|in:Officially Enrolled,For Enlistment,Will Not Enroll,Dropped'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        // Nobody locks themselves out: no turning off or demoting your own account.
        if ((string) $u->id === (string) auth()->id()) {
            if (($request->has('isActive') && !$request->boolean('isActive')) || ($request->has('role') && $request->role !== $u->role)) {
                return response()->json(['error' => 'You cannot turn off or change the role of your own account.', 'code' => 'SELF_CHANGE'], 409);
            }
        }

        $updateData = [];
        if ($request->has('middleName')) $updateData['middle_name'] = $request->middleName;
        if ($request->has('studentNumber')) $updateData['student_number'] = $request->studentNumber ?: null;
        if ($request->has('program')) $updateData['program'] = $request->program;
        if ($request->has('enrollmentStatus')) $updateData['enrollment_status'] = $request->enrollmentStatus;
        if ($request->has('firstName')) $updateData['first_name'] = $request->firstName;
        if ($request->has('lastName')) $updateData['last_name'] = $request->lastName;
        if ($request->has('isActive')) $updateData['is_active'] = $request->isActive;
        if ($request->has('role')) $updateData['role'] = $request->role;
        if ($request->has('yearLevel')) $updateData['year_level'] = $request->yearLevel;
        if ($request->has('block')) $updateData['block'] = $request->block;

        $u->update($updateData);

        return response()->json([
            'user' => $this->transformUser($u)
        ]);
    }

    public function delete(Request $request)
    {
        $userId = $request->query('userId');
        if (!$userId) {
            return response()->json(['error' => 'User ID is required'], 400);
        }

        $u = User::find($userId);
        if (!$u) {
            return response()->json(['error' => 'User not found'], 404);
        }

        if ((string) $u->id === (string) auth()->id()) {
            return response()->json(['error' => 'You cannot delete your own account.', 'code' => 'SELF_DELETE'], 409);
        }

        // Deleting an account would also erase what it is linked to (requests,
        // replacement cases, equipment it added, history), so an account with
        // records is turned off instead.
        if ($this->hasRecords((int) $u->id)) {
            return response()->json([
                'error' => 'This account has requests, equipment or history that would be erased. Turn the account off instead.',
                'code' => 'HAS_RECORDS',
            ], 409);
        }

        $u->delete();

        return response()->json([
            'success' => true,
            'message' => 'User deleted successfully'
        ]);
    }

    /** True when deleting the user would cascade away records worth keeping. */
    private function hasRecords(int $userId): bool
    {
        $links = [
            'borrow_requests' => ['student_id', 'instructor_id', 'created_by'],
            'replacement_obligations' => ['student_id', 'created_by'],
            'inventory_items' => ['created_by'],
            'inventory_categories' => ['created_by'],
            'donations' => ['created_by'],
            'walk_in_transactions' => ['created_by', 'returned_by', 'student_id'],
            'deleted_inventory_items' => ['deleted_by'],
            'deleted_inventory_categories' => ['deleted_by'],
            'inventory_history' => ['user_id'],
            'support_tickets' => ['student_id'],
            'support_ticket_messages' => ['sender_id'],
        ];
        foreach ($links as $table => $columns) {
            if (!\Illuminate\Support\Facades\Schema::hasTable($table)) continue;
            foreach ($columns as $column) {
                if (\Illuminate\Support\Facades\Schema::hasColumn($table, $column)
                    && \Illuminate\Support\Facades\DB::table($table)->where($column, $userId)->exists()) {
                    return true;
                }
            }
        }
        return false;
    }

    public function stream()
    {
        // Fingerprints are polled inside the stream and pushed the moment
        // they move; see StreamService for why the connection is short-lived.
        return StreamService::respond([
            'user_change' => [ChangeSignatures::class, 'users'],
        ], auth()->user());
    }

    // ==========================================
    // PROFILE MANAGEMENT (LOGGED-IN USER)
    // ==========================================

    public function getProfile()
    {
        $user = auth()->user();
        return response()->json([
            'user' => $this->transformUser($user)
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = auth()->user();

        $validator = Validator::make($request->all(), [
            'firstName' => 'required|string|max:100',
            'lastName' => 'required|string|max:100',
            'yearLevel' => 'nullable|string',
            'block' => 'nullable|string'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user->first_name = $request->firstName;
        $user->last_name = $request->lastName;
        $user->year_level = $request->yearLevel;
        $user->block = $request->block;
        $user->save();

        return response()->json([
            'user' => $this->transformUser($user)
        ]);
    }

    public function uploadProfilePhoto(Request $request)
    {
        $user = auth()->user();
        $photoPrefix = StorageService::profilePhotoPrefix($user->id);

        // Check if pre-uploaded profile photo details are provided (e.g. from SvelteKit BFF)
        if ($request->filled('profile_photo_url') || $request->filled('profile_photo_public_id')) {
            // Only a photo in this user's own folder of our own Cloudinary account:
            // public id "<folder>/profiles/<userId>/<name>", URL on res.cloudinary.com/<cloud>/
            // whose path ends in that public id.
            $urlPrefix = StorageService::cloudinaryUrlPrefix();
            if (!$urlPrefix) {
                return response()->json(['error' => 'Storage service not configured'], 503);
            }

            $validator = Validator::make($request->all(), [
                'profile_photo_url' => ['required', 'string', 'max:2048', 'url:https', 'starts_with:' . $urlPrefix . 'image/upload/'],
                'profile_photo_public_id' => ['required', 'string', 'max:255', 'starts_with:' . $photoPrefix, 'not_regex:/\.\.|[\s?#\\\\]/'],
            ]);

            if ($validator->fails()) {
                return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
            }

            $publicId = (string) $request->profile_photo_public_id;
            $urlPath = (string) parse_url((string) $request->profile_photo_url, PHP_URL_PATH);
            $urlPathNoExt = preg_replace('/\.[A-Za-z0-9]+$/', '', $urlPath);
            if (!str_ends_with($urlPathNoExt, '/' . $publicId) && !str_ends_with($urlPath, '/' . $publicId)) {
                return response()->json(['error' => 'Validation failed', 'details' => ['profile_photo_url' => ['The photo URL does not match its public id.']]], 400);
            }

            // Delete old profile photo if exists and is different
            if ($user->profile_photo_public_id && $user->profile_photo_public_id !== $publicId) {
                StorageService::delete($user->profile_photo_public_id, 'profiles', $photoPrefix);
            }

            $user->profile_photo_url = $request->profile_photo_url;
            $user->profile_photo_public_id = $request->profile_photo_public_id;
            $user->save();

            return response()->json([
                'user' => $this->transformUser($user)
            ]);
        }

        // Otherwise fallback to standard file upload validation and processing
        $validator = Validator::make($request->all(), [
            'file' => 'required|image|max:5120' // Max 5MB
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $file = $request->file('file');

        // Delete old profile photo if exists
        if ($user->profile_photo_public_id) {
            StorageService::delete($user->profile_photo_public_id, 'profiles', $photoPrefix);
        }

        try {
            $uploadResult = StorageService::upload($file, 'profiles', rtrim($photoPrefix, '/'));

            $user->profile_photo_url = $uploadResult['url'];
            // A local-disk fallback returns a bare file name; keep it under the same prefix.
            $user->profile_photo_public_id = str_starts_with($uploadResult['filename'], $photoPrefix)
                ? $uploadResult['filename']
                : $photoPrefix . basename($uploadResult['filename']);
            $user->save();

            return response()->json([
                'user' => $this->transformUser($user)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Upload failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function removeProfilePhoto()
    {
        $user = auth()->user();

        if ($user->profile_photo_public_id) {
            StorageService::delete($user->profile_photo_public_id, 'profiles', StorageService::profilePhotoPrefix($user->id));
        }

        $user->profile_photo_url = null;
        $user->profile_photo_public_id = null;
        $user->save();

        return response()->json([
            'user' => $this->transformUser($user)
        ]);
    }

    public function changePassword(Request $request)
    {
        $user = auth()->user();

        $validator = Validator::make($request->all(), [
            'currentPassword' => 'required|string',
            // Same rule the profile and first-login forms show.
            'newPassword' => ['required', 'string', Password::min(8)->mixedCase()->numbers()->symbols()],
        ], [], ['newPassword' => 'new password']);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first(), 'details' => $validator->errors()], 400);
        }

        if (!Hash::check($request->currentPassword, $user->password)) {
            return response()->json(['error' => 'Current password is incorrect'], 400);
        }

        // A starting password has to be replaced by a different one.
        if ($user->must_change_password && Hash::check($request->newPassword, $user->password)) {
            return response()->json(['error' => 'Choose a password different from the starting password.'], 400);
        }

        $user->password = Hash::make($request->newPassword);
        $user->must_change_password = false;
        $user->save();

        // Sign every other device out: end the other sessions and drop every
        // "Keep me signed in" token. The session making this change stays.
        $currentSid = $request->attributes->get('session_id');
        DB::table('user_sessions')
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->when($currentSid, fn ($q) => $q->where('id', '!=', $currentSid))
            ->update(['revoked_at' => Carbon::now(), 'revoked_reason' => 'password_changed']);
        DB::table('remember_tokens')->where('user_id', $user->id)->delete();

        return response()->json(['success' => true]);
    }

    public function profileStream()
    {
        return new StreamedResponse(function () {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }

            echo "retry: 15000\n";
            echo "event: connected\n";
            echo "data: {}\n\n";
            flush();

            $hasMultipleWorkers = function_exists('pcntl_fork') && getenv('PHP_CLI_SERVER_WORKERS') && intval(getenv('PHP_CLI_SERVER_WORKERS')) > 1;
            if (php_sapi_name() !== 'cli-server' || $hasMultipleWorkers) {
                // Heartbeat
                $start = time();
                while (time() - $start < 30) {
                    echo ": keepalive\n\n";
                    flush();
                    sleep(10);
                }
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
