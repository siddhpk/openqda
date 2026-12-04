/**
 * How this computer's Tailscale node stands, in the terms of the
 * Collaboration page (mirrors App\Services\Collab\Connection). "Running" is
 * not the only good news: a computer that signed in before only needs to
 * reconnect, and does so by itself after a restart.
 * @module
 */

export const CONNECTED = 'connected';
export const STARTING = 'starting';
export const PAUSED = 'paused';
export const APPROVAL = 'approval';
export const SIGNIN = 'signin';
export const UNAVAILABLE = 'unavailable';

/**
 * @param {object|null|undefined} ts the launcher's Tailscale status
 * @return {'connected'|'starting'|'paused'|'approval'|'signin'|'unavailable'}
 */
export const connectionState = (ts) => {
  const state = ts?.state ?? 'Unavailable';
  if (state === 'Running') return CONNECTED;
  if (state === 'Unavailable') return UNAVAILABLE;
  if (state === 'NeedsMachineAuth') return APPROVAL;
  if (!ts.signed_in || state === 'NeedsLogin') return SIGNIN;
  return ts.started ? STARTING : PAUSED;
};

/** Short labels for the state chip. */
export const connectionLabel = (ts) =>
  ({
    [CONNECTED]: 'Connected',
    [STARTING]: 'Reconnecting…',
    [PAUSED]: 'Disconnected',
    [APPROVAL]: 'Waiting for approval',
    [SIGNIN]: ts?.state === 'NeedsLogin' ? 'Sign-in needed' : 'Not connected',
    [UNAVAILABLE]: 'Unavailable',
  })[connectionState(ts)];
