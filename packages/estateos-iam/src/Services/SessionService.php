<?php

namespace EstateOS\IAM\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Server-side session registry. Sessions use Laravel's database driver; IAM keeps
 * metadata keyed by SHA-256(session id) so raw session ids are never exposed.
 * Revocation deletes the server-side session row (immediate logout on that device)
 * and cycles the remember token when all of a user's sessions are revoked.
 */
class SessionService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public static function hash(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    public function register(Request $request, int $userId, ?int $orgId): void
    {
        $now = now();
        DB::table('iam_session_metadata')->updateOrInsert(
            ['session_hash' => self::hash($request->session()->getId())],
            [
                'user_id' => $userId,
                'organization_id' => $orgId,
                'ip_address' => $request->ip(),
                'device' => Str::limit((string) $request->userAgent(), 250),
                'authenticated_at' => $now,
                'last_seen_at' => $now,
                'revoked_at' => null,
            ],
        );
    }

    /** Called on each protected request; writes at most once per interval. */
    public function touch(Request $request, int $userId, int $orgId): void
    {
        $session = $request->session();
        $last = (int) $session->get('iam.touched_at', 0);
        $hash = self::hash($session->getId());
        if (time() - $last < (int) config('iam.session.activity_write_seconds', 60) && $session->get('iam.touched_hash') === $hash) {
            return;
        }
        $updated = DB::table('iam_session_metadata')->where('session_hash', $hash)->whereNull('revoked_at')
            ->update(['last_seen_at' => now(), 'organization_id' => $orgId, 'ip_address' => $request->ip()]);
        // Never resurrect a revoked session: only register when no row exists at all.
        if (! $updated && ! DB::table('iam_session_metadata')->where('session_hash', $hash)->exists()) {
            $this->register($request, $userId, $orgId);
        }
        $session->put('iam.touched_at', time());
        $session->put('iam.touched_hash', $hash);
    }

    public function isRevoked(string $sessionId): bool
    {
        return DB::table('iam_session_metadata')->where('session_hash', self::hash($sessionId))->whereNotNull('revoked_at')->exists();
    }

    /** Base query of live sessions (unrevoked, not idle-expired). */
    public function liveQuery(?int $orgId = null, ?int $userId = null)
    {
        $idle = (int) config('session.lifetime', 30);

        return DB::table('iam_session_metadata as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->whereNull('m.revoked_at')
            ->where('m.last_seen_at', '>', now()->subMinutes($idle))
            ->where('m.authenticated_at', '>', now()->subMinutes((int) config('iam.session.absolute_minutes', 720)))
            ->when($orgId, fn ($q) => $q->where('m.organization_id', $orgId))
            ->when($userId, fn ($q) => $q->where('m.user_id', $userId));
    }

    public function revokeByHash(string $hash, ?int $actorId, string $reason): int
    {
        $meta = DB::table('iam_session_metadata')->where('session_hash', $hash)->whereNull('revoked_at')->first();
        if (! $meta) {
            return 0;
        }
        $this->deleteSessionRows([$hash]);
        DB::table('iam_session_metadata')->where('id', $meta->id)
            ->update(['revoked_at' => now(), 'revoked_by' => $actorId, 'revoke_reason' => Str::limit($reason, 115)]);

        return 1;
    }

    /** Revoke every session (and remember-me token) of a user, optionally keeping the current one. */
    public function revokeAllForUser(int $userId, ?int $actorId, string $reason, ?string $exceptSessionId = null): int
    {
        $exceptHash = $exceptSessionId ? self::hash($exceptSessionId) : null;
        $hashes = DB::table('iam_session_metadata')->where('user_id', $userId)->whereNull('revoked_at')
            ->when($exceptHash, fn ($q) => $q->where('session_hash', '!=', $exceptHash))
            ->pluck('session_hash')->all();

        // Also kill sessions that have no metadata yet.
        DB::table('sessions')->where('user_id', $userId)
            ->when($exceptSessionId, fn ($q) => $q->where('id', '!=', $exceptSessionId))
            ->delete();
        $this->deleteSessionRows($hashes);
        DB::table('iam_session_metadata')->whereIn('session_hash', $hashes ?: ['-'])
            ->update(['revoked_at' => now(), 'revoked_by' => $actorId, 'revoke_reason' => Str::limit($reason, 115)]);
        if (! $exceptSessionId) {
            DB::table('users')->where('id', $userId)->update(['remember_token' => Str::random(60)]);
        }

        return count($hashes);
    }

    /** Enforce the concurrent session limit by revoking the oldest sessions. */
    public function enforceConcurrency(int $userId, int $max, string $currentSessionId): void
    {
        $current = self::hash($currentSessionId);
        $live = $this->liveQuery(null, $userId)->where('m.session_hash', '!=', $current)
            ->orderByDesc('m.last_seen_at')->pluck('m.session_hash')->all();
        foreach (array_slice($live, max($max - 1, 0)) as $hash) {
            $this->revokeByHash($hash, null, 'concurrent_session_limit');
        }
    }

    public function recordLoginEvent(string $event, ?int $userId, ?int $orgId, ?string $identifier, ?string $reason, ?Request $request = null): void
    {
        $request ??= request();
        DB::table('iam_login_events')->insert([
            'user_id' => $userId,
            'organization_id' => $orgId,
            'identifier_hash' => $identifier !== null ? hash('sha256', mb_strtolower(trim($identifier))) : null,
            'event' => $event,
            'reason' => $reason,
            'ip_address' => $request?->ip(),
            'device' => Str::limit((string) $request?->userAgent(), 250),
            'created_at' => now(),
        ]);
    }

    /** @param list<string> $hashes */
    private function deleteSessionRows(array $hashes): void
    {
        if (! $hashes) {
            return;
        }
        if (DB::getDriverName() === 'mysql') {
            DB::table('sessions')->whereIn(DB::raw('SHA2(id, 256)'), $hashes)->delete();

            return;
        }
        foreach (DB::table('sessions')->pluck('id') as $id) {
            if (in_array(self::hash($id), $hashes, true)) {
                DB::table('sessions')->where('id', $id)->delete();
            }
        }
    }
}
