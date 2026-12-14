<?php

namespace App\Services\Notifications\Channels;

use App\Enums\DeliveryStatus;
use App\Models\PushToken;
use App\Models\User;
use App\Services\Notifications\ChannelDriver;
use App\Services\Notifications\ChannelResult;
use App\Services\Notifications\NotificationMessage;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Push through the Expo push service (free; NOTIFY_PUSH_PROVIDER=expo).
 * Sends to every registered device of the user and forgets tokens Expo
 * reports as no longer registered. Needs a native build with an EAS
 * project id (KNOWN_ISSUES): not verified on a device yet.
 */
class ExpoPushChannel implements ChannelDriver
{
    public const ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    public function provider(): string
    {
        return 'expo';
    }

    public function send(User $user, NotificationMessage $message, string $locale): ChannelResult
    {
        $tokens = $user->pushTokens()->pluck('token')->all();
        if ($tokens === []) {
            return ChannelResult::skipped('no_push_token');
        }

        $payload = array_map(fn (string $token) => [
            'to' => $token,
            'title' => $message->title($locale),
            'body' => $message->body($locale),
            'data' => ['kind' => $message->kind, ...$message->data],
            'sound' => 'default',
        ], $tokens);

        try {
            $request = Http::acceptJson()->timeout(10);
            if ($accessToken = config('legalworkspace.notifications.channels.push.expo_access_token')) {
                $request = $request->withToken((string) $accessToken);
            }
            $response = $request->post(self::ENDPOINT, $payload);
        } catch (Throwable) {
            return ChannelResult::failed('expo_unreachable');
        }

        if (! $response->successful()) {
            return ChannelResult::failed('expo_http_'.$response->status());
        }

        $ok = null;
        $error = null;
        foreach ((array) $response->json('data', []) as $i => $ticket) {
            if (($ticket['status'] ?? null) === 'ok') {
                $ok ??= (string) ($ticket['id'] ?? '');
            } else {
                $error = (string) ($ticket['details']['error'] ?? 'expo_error');
                if ($error === 'DeviceNotRegistered' && isset($tokens[$i])) {
                    PushToken::query()->where('token', $tokens[$i])->delete();
                }
            }
        }

        return $ok !== null
            ? new ChannelResult(DeliveryStatus::Sent, null, $ok !== '' ? $ok : null)
            : ChannelResult::failed($error ?? 'expo_no_ticket');
    }
}
