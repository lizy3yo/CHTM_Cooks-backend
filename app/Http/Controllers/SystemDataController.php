<?php

namespace App\Http\Controllers;

use App\Services\DataReset;
use App\Services\SampleData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Superadmin settings: switch sample data on or off, and reset all activity.
 * Every call that changes something is in the audit log (SecurityGate).
 */
class SystemDataController extends Controller
{
    private const BACKUP_PAGE = 500;
    private const PASSWORD_TRIES = 5;
    private const PASSWORD_WAIT_SECONDS = 900;

    public function status()
    {
        return response()->json(SampleData::status());
    }

    public function sampleOn()
    {
        return $this->change(function () {
            SampleData::load(Auth::user());
            return SampleData::status();
        }, 'Sample data could not be added. Nothing was changed.');
    }

    public function sampleOff()
    {
        return $this->change(
            fn () => SampleData::remove(Auth::user()) + SampleData::status(),
            'Sample data could not be removed. Nothing was changed.'
        );
    }

    public function resetPreview()
    {
        return response()->json(DataReset::preview() + ['backupTables' => DataReset::BACKUP_TABLES]);
    }

    /** GET /api/system-data/backup/{table}?after=id — one page of rows, before a reset. */
    public function backup(Request $request, string $table)
    {
        if (!in_array($table, DataReset::BACKUP_TABLES, true)) {
            return response()->json(['error' => 'Unknown table'], 404);
        }
        $rows = DataReset::backupPage($table, max(0, $request->integer('after')), self::BACKUP_PAGE);

        return response()->json([
            'rows' => $rows,
            'next' => $rows->count() === self::BACKUP_PAGE ? (int) $rows->last()->id : null,
        ]);
    }

    /** POST /api/system-data/reset — body: confirm ("RESET") and the superadmin's password. */
    public function reset(Request $request)
    {
        if ($request->input('confirm') !== 'RESET') {
            return response()->json(['error' => 'Type RESET to confirm.'], 422);
        }
        // Counted per account, after the role check: nobody else can use it up.
        $tries = 'system-data-reset:' . Auth::id();
        if (RateLimiter::tooManyAttempts($tries, self::PASSWORD_TRIES)) {
            return response()->json([
                'error' => 'Too many wrong passwords. Try again in ' . max(1, (int) ceil(RateLimiter::availableIn($tries) / 60)) . ' minutes.',
                'code' => 'RATE_LIMITED',
            ], 429);
        }
        $password = $request->input('password');
        if (!is_string($password) || !Hash::check($password, Auth::user()->password)) {
            RateLimiter::hit($tries, self::PASSWORD_WAIT_SECONDS);
            return response()->json(['error' => 'That password is not correct. Nothing was reset.', 'code' => 'WRONG_PASSWORD'], 422);
        }

        RateLimiter::clear($tries);

        return $this->change(
            fn () => DataReset::run(Auth::user()) + ['status' => SampleData::status()],
            'The reset did not finish. Nothing was changed.'
        );
    }

    private function change(\Closure $work, string $failed)
    {
        try {
            return response()->json($work());
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            Log::error('System data change failed: ' . $e->getMessage(), ['exception' => $e]);
            return response()->json(['error' => $failed], 500);
        }
    }
}
