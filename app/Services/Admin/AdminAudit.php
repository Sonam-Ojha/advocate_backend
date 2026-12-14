<?php

namespace App\Services\Admin;

use App\Models\AdminAuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The only writer of `admin_audit_logs` (Phase 16, D4; SUPER_ADMIN_REQUIREMENTS §8). Services record what changed, with
 * before / after values of non-confidential fields only; the `admin` middleware records any admin write that a service did
 * not describe, so no admin write goes unlogged. Never pass passwords, keys, tokens, codes or practice data.
 */
class AdminAudit
{
    /** Keys that are never stored, even if a caller passes them. */
    private const SECRET_KEYS = ['password', 'password_confirmation', 'api_key', 'secret', 'token', 'code', 'otp', 'key'];

    public function __construct(private readonly AdminAccess $access) {}

    /**
     * @param  array{type?: string, uuid?: string|null}  $target
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(
        string $action,
        string $module,
        array $target = [],
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
        string $result = 'succeeded',
        ?User $actor = null,
    ): AdminAuditLog {
        $request = request();
        $actor ??= $request->user();
        $admin = $actor !== null ? $this->access->rowOf($actor) : null;
        $changes = $before === null && $after === null ? null : [
            'before' => $before === null ? null : $this->clean($before),
            'after' => $after === null ? null : $this->clean($after),
        ];

        $entry = AdminAuditLog::query()->create([
            'admin_user_id' => $actor?->id,
            'admin_level' => $admin?->level?->value,
            'admin_role' => $admin?->isOwner() ? 'owner' : $admin?->role?->key,
            'action' => Str::limit($action, 100, ''),
            'module' => Str::limit($module, 40, ''),
            'target_type' => $target['type'] ?? null,
            'target_uuid' => $target['uuid'] ?? null,
            'changes' => $changes,
            'reason' => $reason === null ? null : Str::limit($reason, 1000, ''),
            'result' => $result,
            'request_id' => $this->requestId($request),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 255, ''),
        ]);
        $request->attributes->set('admin_audit_recorded', true);

        return $entry;
    }

    public function recordedThisRequest(Request $request): bool
    {
        return (bool) $request->attributes->get('admin_audit_recorded', false);
    }

    public function requestId(Request $request): string
    {
        $id = $request->attributes->get('admin_request_id');
        if (! is_string($id)) {
            $header = (string) $request->headers->get('X-Request-Id', '');
            $id = Str::isUuid($header) ? $header : (string) Str::uuid();
            $request->attributes->set('admin_request_id', $id);
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function clean(array $values): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            if (in_array(strtolower((string) $key), self::SECRET_KEYS, true) || str_contains(strtolower((string) $key), 'password')) {
                continue;
            }
            $out[$key] = is_array($value) ? $this->clean($value) : (is_string($value) ? Str::limit($value, 500) : $value);
        }

        return $out;
    }
}
