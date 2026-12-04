import { describe, expect, it } from 'vitest';
import { connectionLabel, connectionState } from './connection.js';

describe('connectionState', () => {
  it('treats only a never signed-in computer as needing a sign-in', () => {
    expect(connectionState({ state: 'Running' })).toBe('connected');
    expect(
      connectionState({ state: 'Starting', signed_in: true, started: true })
    ).toBe('starting');
    expect(
      connectionState({ state: 'NoState', signed_in: true, started: true })
    ).toBe('starting');
    expect(
      connectionState({ state: 'Stopped', signed_in: true, started: false })
    ).toBe('paused');
    expect(
      connectionState({ state: 'Stopped', signed_in: false, started: false })
    ).toBe('signin');
    expect(
      connectionState({ state: 'NeedsLogin', signed_in: true, started: true })
    ).toBe('signin');
    expect(connectionState({ state: 'NeedsMachineAuth' })).toBe('approval');
    expect(connectionState({ state: 'Unavailable' })).toBe('unavailable');
    expect(connectionState(undefined)).toBe('unavailable');
  });

  it('labels every state, including the ones without a Tailscale name', () => {
    expect(
      connectionLabel({ state: 'NoState', signed_in: true, started: true })
    ).toBe('Reconnecting…');
    expect(
      connectionLabel({ state: 'Stopped', signed_in: true, started: false })
    ).toBe('Disconnected');
    expect(connectionLabel({ state: 'NeedsLogin' })).toBe('Sign-in needed');
  });
});
