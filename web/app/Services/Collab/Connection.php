<?php

namespace App\Services\Collab;

/**
 * How this computer's Tailscale node stands, in the terms the Collaboration
 * page uses. "Running" is not the only good news: a computer that signed in
 * before only needs to reconnect (it does so by itself after a restart).
 *
 *   connected    in the team network
 *   starting     signed in before and coming up (for example just after launch)
 *   paused       signed in before, disconnected on purpose (Disconnect)
 *   approval     waiting for the network's admin to approve this device
 *   signin       never signed in on this computer (or signed out)
 *   unavailable  the collaboration service is not running
 */
final class Connection
{
    public const CONNECTED = 'connected';

    public const STARTING = 'starting';

    public const PAUSED = 'paused';

    public const APPROVAL = 'approval';

    public const SIGNIN = 'signin';

    public const UNAVAILABLE = 'unavailable';

    public static function of(?array $ts): string
    {
        $state = (string) ($ts['state'] ?? 'Unavailable');
        $signedIn = (bool) ($ts['signed_in'] ?? false);
        $started = (bool) ($ts['started'] ?? false);

        return match (true) {
            $state === 'Running' => self::CONNECTED,
            $state === 'Unavailable' || $ts === null => self::UNAVAILABLE,
            $state === 'NeedsMachineAuth' => self::APPROVAL,
            ! $signedIn || $state === 'NeedsLogin' => self::SIGNIN,
            $started => self::STARTING,
            default => self::PAUSED,
        };
    }

    /** What the person should do, for a reason other than "connected". */
    public static function message(string $reason): string
    {
        return match ($reason) {
            self::STARTING => 'OpenQDA is reconnecting to Tailscale. This continues by itself in a moment.',
            self::PAUSED => 'This computer is disconnected from Tailscale. Reconnect it (no new sign-in is needed), then join.',
            self::APPROVAL => 'This computer waits for the Tailscale network\'s admin to approve it. Joining continues once it is approved.',
            self::UNAVAILABLE => 'The collaboration service of OpenQDA is not running. Restart OpenQDA.',
            default => 'Sign in to Tailscale with your own free account first. OpenQDA joins as its own device, separately from a Tailscale app on this computer.',
        };
    }
}
